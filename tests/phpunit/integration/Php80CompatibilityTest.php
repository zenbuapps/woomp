<?php
/**
 * PHP 8.0 相容性檢查
 *
 * PHP 8.0 讀到 8.1 以上的語法會整頁錯誤（PAYUNi 的 enum 曾讓結帳頁 500）。wp-env 用的是較新的 PHP，
 * 平常測不出來，所以這裡用 php-parser 以 PHP 8.0 的規則檢查會打包進 zip 的所有 PHP 檔，任何 PHP 版本都能跑。
 *
 * 檢查語法、函式與類別；沒有檢查 8.1 以上才有的常數、物件方法與參數名稱。
 *
 * @package Woomp\Tests
 */

use J7\Payuni\Shared\Enums\ECreditTokenType;
use J7\Payuni\Shared\Enums\EMode;
use J7\Payuni\Shared\Enums\EOrderStatus;
use J7\Payuni\Shared\Enums\EUseTokenType;
use PhpParser\Node;

/**
 * @group core
 * @group payuni
 */
class Php80CompatibilityTest extends WP_UnitTestCase {

	/** 唯一允許 enum 語法的目錄，只能由 v3/Shared/Enums/ 的同名檔案確認版本後載入 */
	private const NATIVE_ENUM_DIR = 'includes/payuni/enums-php81/';

	private const ENUM_DIR = 'includes/payuni/v3/Shared/Enums/';

	/** PHP 8.1 以上才有的函式 */
	private const NEW_FUNCTIONS = 'array_all array_any array_find array_find_key array_first array_is_list array_last clamp curl_multi_get_handles curl_share_init_persistent curl_upkeep enum_exists fdatasync fpow fsync get_error_handler get_exception_handler http_clear_last_response_headers http_get_last_response_headers imageavif imagecreatefromavif ini_parse_quantity json_validate libxml_get_external_entity_loader mb_lcfirst mb_ltrim mb_rtrim mb_str_pad mb_trim mb_ucfirst memory_reset_peak_usage mysqli_execute_query openssl_cipher_key_length request_parse_body str_decrement str_increment stream_context_set_options';

	/** PHP 8.1 以上才有的類別（命名空間類別見 is_new_class()） */
	private const NEW_CLASSES = 'backedenum unitenum curlstringfile dateerror dateexception dateinvalidoperationexception dateinvalidtimezoneexception datemalformedintervalstringexception datemalformedperiodstringexception datemalformedstringexception dateobjecterror daterangeerror fiber fibererror reflectionconstant reflectionenum reflectionenumbackedcase reflectionenumunitcase reflectionfiber reflectionintersectiontype requestparsebodyexception roundingmode sensitiveparametervalue sqlite3exception';

	/** 外掛根目錄 */
	private function root(): string {
		return WOOMP_PLUGIN_DIR_TEST;
	}

	/**
	 * 會打包進 zip 的 PHP 檔（與 build.mjs 的白名單一致，vendor 排除開發用套件）
	 *
	 * @return string[] 相對路徑
	 */
	private function shipped_files(): array {
		$root      = $this->root();
		$installed = json_decode( file_get_contents( $root . 'vendor/composer/installed.json' ), true );
		$skip      = array_map( fn( $name ) => "vendor/{$name}/", $installed['dev-package-names'] );
		$files     = array_map( 'basename', glob( $root . '*.php' ) );

		preg_match( '/INCLUDE_DIRS = \[([^\]]+)\]/', file_get_contents( $root . 'build.mjs' ), $match );
		preg_match_all( "/'([\w-]+)'/", $match[1] ?? '', $dirs );
		$this->assertContains( 'vendor', $dirs[1], '讀不到 build.mjs 的打包目錄清單' );

		foreach ( $dirs[1] as $dir ) {
			$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . $dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iterator as $file ) {
				$path = substr( $file->getPathname(), strlen( $root ) );
				if ( 'php' !== $file->getExtension() || array_filter( $skip, fn( $prefix ) => 0 === strpos( $path, $prefix ) ) ) {
					continue;
				}
				$files[] = $path;
			}
		}
		return $files;
	}

	/**
	 * 找出 PHP 8.0 不能用的寫法
	 *
	 * @param string $code PHP 原始碼
	 * @return string[] 例如「第 3 行：enum」
	 */
	private function find_problems( string $code ): array {
		$parser = ( new PhpParser\ParserFactory() )->createForVersion( PhpParser\PhpVersion::fromString( '8.0' ) );
		try {
			$ast = $parser->parse( $code );
		} catch ( PhpParser\Error $e ) {
			return [ "第 {$e->getStartLine()} 行：語法錯誤 {$e->getRawMessage()}" ];
		}

		$traverser = new PhpParser\NodeTraverser( new PhpParser\NodeVisitor\NameResolver() );
		$ast       = $traverser->traverse( $ast );
		$finder    = new PhpParser\NodeFinder();
		$problems  = [];
		$finder->find(
			$ast,
			function ( Node $node ) use ( &$problems, $finder ): bool {
				foreach ( $this->describe( $node, $finder ) as $problem ) {
					$problems[] = "第 {$node->getStartLine()} 行：{$problem}";
				}
				return false;
			}
		);
		return $problems;
	}

	/**
	 * 單一節點的問題
	 *
	 * @param Node                 $node   語法節點
	 * @param PhpParser\NodeFinder $finder 節點搜尋器
	 * @return string[]
	 */
	private function describe( Node $node, PhpParser\NodeFinder $finder ): array {
		$out     = [];
		$has_new = fn( $expr ) => $expr && $finder->findFirstInstanceOf( [ $expr ], Node\Expr\New_::class );

		if ( $node instanceof Node\Expr\CallLike && $node->isFirstClassCallable() ) {
			$out[] = 'first-class callable（foo(...)）';
		}
		if ( $node instanceof Node\IntersectionType ) {
			$out[] = '交集型別（A&B）';
		}
		if ( $node instanceof Node\FunctionLike || $node instanceof Node\Param || $node instanceof Node\Stmt\Property ) {
			// PHP 8.0 把 never、true 當成類別名稱，所以節點可能是 Name 而不是 Identifier
			$type    = $node instanceof Node\FunctionLike ? $node->getReturnType() : $node->type;
			$type    = $type instanceof Node\NullableType ? $type->type : $type;
			$members = $type instanceof Node\UnionType ? $type->types : array_filter( [ $type ] );
			foreach ( $members as $member ) {
				$name = strtolower( $member instanceof Node\Name ? $member->getLast() : (string) ( $member->name ?? '' ) );
				if ( in_array( $name, [ 'never', 'true' ], true ) || ( 1 === count( $members ) && in_array( $name, [ 'null', 'false' ], true ) ) ) {
					$out[] = "{$name} 型別";
				}
			}
		}
		if ( $node instanceof Node\Stmt\ClassConst ) {
			if ( $node->isFinal() ) {
				$out[] = 'final 常數';
			}
			if ( $node->type ) {
				$out[] = '有型別的類別常數';
			}
		}
		if ( $node instanceof Node\Stmt\Trait_ && array_filter( $node->stmts, fn( $stmt ) => $stmt instanceof Node\Stmt\ClassConst ) ) {
			$out[] = 'trait 內的常數';
		}
		if ( $node instanceof Node\Param || $node instanceof Node\StaticVar ) {
			$default = $node->default;
			if ( $has_new( $default ) ) {
				$out[] = '預設值使用 new';
			}
		}
		if ( $node instanceof Node\Expr\ClassConstFetch && ! $node->name instanceof Node\Identifier ) {
			$out[] = '動態讀取類別常數';
		}
		if ( $node instanceof Node\Scalar\Int_ && preg_match( '/^0o/i', (string) $node->getAttribute( 'rawValue' ) ) ) {
			$out[] = '0o 八進位數字';
		}
		if ( $node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name && in_array( strtolower( $node->name->getLast() ), explode( ' ', self::NEW_FUNCTIONS ), true ) ) {
			$out[] = "函式 {$node->name->getLast()}()";
		}

		$classes = [];
		if ( $node instanceof Node\Expr\New_ || $node instanceof Node\Expr\StaticCall || $node instanceof Node\Expr\ClassConstFetch ) {
			$is_class_name = $node instanceof Node\Expr\ClassConstFetch && $node->name instanceof Node\Identifier && 'class' === $node->name->toLowerString();
			$classes[]     = $is_class_name ? null : $node->class;
		} elseif ( $node instanceof Node\Stmt\Class_ ) {
			$classes = array_merge( [ $node->extends ], $node->implements );
		}
		foreach ( $classes as $class ) {
			if ( $class instanceof Node\Name && $this->is_new_class( $class->toLowerString() ) ) {
				$out[] = "類別 {$class}";
			}
		}
		return $out;
	}

	/** 是否為 PHP 8.1 以上才有的類別 */
	private function is_new_class( string $name ): bool {
		return in_array( $name, explode( ' ', self::NEW_CLASSES ), true ) || 1 === preg_match( '/^(random|dom|uri|io\\\\poll|pdo)\\\\/', $name );
	}

	/** 打包進 zip 的 PHP 檔都不能使用 PHP 8.1 以上才有的寫法 */
	public function test_shipped_files_run_on_php_80(): void {
		$files = $this->shipped_files();
		$this->assertGreaterThan( 300, count( $files ), '檢查的檔案太少，掃描範圍可能有誤' );

		$failures = [];
		foreach ( $files as $file ) {
			if ( 0 === strpos( $file, self::NATIVE_ENUM_DIR ) ) {
				continue;
			}
			$code = file_get_contents( $this->root() . $file );
			foreach ( $this->find_problems( $code ) as $problem ) {
				$failures[] = "{$file} {$problem}";
			}
			// 原生 enum 檔只能由確認過 PHP 版本的檔案載入
			if ( false !== strpos( $code, '/enums-php81/' ) && 0 !== strpos( $file, self::ENUM_DIR ) ) {
				$failures[] = "{$file} 不可直接載入 enums-php81";
			}
		}
		$this->assertSame( [], $failures, "以下寫法在 PHP 8.0 會出錯：\n" . implode( "\n", $failures ) );
	}

	/**
	 * 檢查本身要抓得到各種新寫法
	 *
	 * @dataProvider provide_new_syntax
	 *
	 * @param string $code PHP 原始碼
	 */
	public function test_checker_detects_new_syntax( string $code ): void {
		$this->assertNotSame( [], $this->find_problems( "<?php\n" . $code ), $code );
	}

	/** @return array<string, string[]> */
	public function provide_new_syntax(): array {
		return [
			'enum'          => [ 'enum A: string { case B = "b"; }' ],
			'readonly 屬性' => [ 'class A { public readonly int $b; }' ],
			'readonly 建構' => [ 'class A { public function __construct( private readonly int $b ) {} }' ],
			'readonly 類別' => [ 'readonly class A {}' ],
			'never'         => [ 'function a(): never { exit; }' ],
			'callable'      => [ '$a = strlen(...);' ],
			'方法 callable' => [ '$a = $b->c(...);' ],
			'交集型別'      => [ 'function a( A&B $c ) {}' ],
			'new 預設值'    => [ 'function a( $b = new C() ) {}' ],
			'final 常數'    => [ 'class A { final public const B = 1; }' ],
			'常數型別'      => [ 'class A { const string B = "b"; }' ],
			'trait 常數'    => [ 'trait A { const B = 1; }' ],
			'八進位'        => [ '$a = 0o17;' ],
			'true 型別'     => [ 'function a(): true { return true; }' ],
			'動態常數'      => [ '$a = B::{$c};' ],
			'新函式'        => [ 'namespace X; $a = \array_is_list( [] );' ],
			'新類別'        => [ 'namespace X; $a = new \Random\Randomizer();' ],
			'管線運算子'    => [ '$a = $b |> strlen( ... );' ],
		];
	}

	/** PHP 8.0 本來就能用的寫法不可誤判 */
	public function test_checker_accepts_php_80_syntax(): void {
		$code = '<?php
		final class A { private const B = [ 1 ]; public function __construct( private int|string $c = 5, protected ?self $d = null ) {} public static function e( mixed $f ): static { return match ( true ) { default => new static( c: 1 ) }; } }
		$readonly = $a?->b; $c = fn( ...$args ) => f( ...$args ); $d = 0755; $e = \Random\Randomizer::class; function enum() {} function g( ?int $h = null ): int|false { return false; }';
		$this->assertSame( [], $this->find_problems( $code ) );
	}

	/** 原生 enum 與 PHP 8.0 替代類別的項目、值、方法必須一致 */
	public function test_native_enums_match_php_80_classes(): void {
		$parser = ( new PhpParser\ParserFactory() )->createForNewestSupportedVersion();
		$finder = new PhpParser\NodeFinder();
		$native = array_map( 'basename', glob( $this->root() . self::NATIVE_ENUM_DIR . '*.php' ) );
		$this->assertNotEmpty( $native );

		foreach ( $native as $file ) {
			$guard = file_get_contents( $this->root() . self::ENUM_DIR . $file );
			$this->assertStringContainsString( 'if ( \PHP_VERSION_ID >= 80100 ) {', $guard, $file );

			$enum     = $finder->findFirstInstanceOf( $parser->parse( file_get_contents( $this->root() . self::NATIVE_ENUM_DIR . $file ) ), Node\Stmt\Enum_::class );
			$class    = $finder->findFirstInstanceOf( $parser->parse( $guard ), Node\Stmt\Class_::class );
			$expected = [];
			foreach ( $enum->stmts as $stmt ) {
				if ( $stmt instanceof Node\Stmt\EnumCase ) {
					$expected[ $stmt->name->toString() ] = $stmt->expr->value;
				}
			}
			$actual = [];
			foreach ( $class->getConstants()[0]->consts[0]->value->items as $item ) {
				$actual[ $item->key->value ] = $item->value->value;
			}
			$this->assertSame( $expected, $actual, "{$file} 的項目不一致" );

			$printer = new PhpParser\PrettyPrinter\Standard();
			$methods = function ( $type ) use ( $printer ): array {
				$out = [];
				foreach ( $type->getMethods() as $method ) {
					$method              = clone $method;
					$method->stmts       = [];
					$out[ (string) $method->name ] = preg_replace( '#^\s*(/\*\*.*?\*/|//.*?\n)\s*#s', '', $printer->prettyPrint( [ $method ] ) );
				}
				ksort( $out );
				return $out;
			};
			$this->assertSame( $methods( $enum ), $methods( $class ), "{$file} 的方法不一致" );
			foreach ( array_keys( $expected ) as $name ) {
				$this->assertArrayHasKey( $name, $methods( $class ), "{$file} 缺少 {$name}()" );
			}
		}
	}

	/** 各版本 PHP 都能使用的寫法，結果必須相同 */
	public function test_enum_behaviour_is_the_same_on_every_php_version(): void {
		$this->assertSame( 'PROD', EMode::PROD()->value );
		$this->assertSame( 'PROD', EMode::PROD()->name );
		$this->assertSame( EMode::PROD(), EMode::from( 'PROD' ) );
		$this->assertSame( EMode::TEST(), EMode::tryFrom( 'TEST' ) );
		$this->assertNotSame( EMode::TEST(), EMode::PROD() );
		$this->assertNull( EMode::tryFrom( 'NOPE' ) );
		$this->assertSame( [ EMode::TEST(), EMode::PROD() ], EMode::cases() );
		$this->assertInstanceOf( EMode::class, EMode::PROD() );
		$this->assertSame( 'https://sandbox-api.payuni.com.tw/api', EMode::TEST()->base_api_url() );
		$this->assertSame( 'https://api.payuni.com.tw/api', EMode::PROD()->base_api_url() );

		$this->assertSame( [ 1, 2, 3 ], array_map( fn( $case ) => $case->value, EUseTokenType::cases() ) );
		$this->assertSame( EUseTokenType::FORCE_BIND(), EUseTokenType::from( 3 ) );
		$this->assertSame( [ 1, 2 ], [ ECreditTokenType::MEMBER()->value, ECreditTokenType::MERCHANT()->value ] );
		$this->assertSame( EOrderStatus::ON_HOLD(), EOrderStatus::parse( 'wc-on-hold' ) );
		$this->assertSame( EOrderStatus::PENDING(), EOrderStatus::tryParse( 'pending' ) );
		$this->assertSame( [ 'wc-failed', 'failed' ], [ EOrderStatus::FAILED()->value( true ), EOrderStatus::FAILED()->value() ] );

		$this->assertSame( '{"mode":"TEST","type":3}', wp_json_encode( [ 'mode' => EMode::TEST(), 'type' => EUseTokenType::FORCE_BIND() ] ) );
		$this->assertTrue( isset( EMode::TEST()->value ) );
	}

	/** 值不存在時丟出 ValueError */
	public function test_from_rejects_unknown_value(): void {
		$this->expectException( ValueError::class );
		EMode::from( 'NOPE' );
	}

	/** 項目不可修改、複製或序列化 */
	public function test_enum_items_are_immutable(): void {
		$mode   = EMode::TEST();
		$denied = 0;
		foreach (
			[
				function () use ( $mode ) {
					$mode->value = 'PROD';
				},
				fn() => clone $mode,
			] as $attempt
		) {
			try {
				$attempt();
			} catch ( Error $e ) {
				++$denied;
			}
		}
		$this->assertSame( 2, $denied );
		$this->assertSame( 'TEST', EMode::TEST()->value );
	}

	/** PHP 8.1 以上：外部程式原本的寫法照常可用 */
	public function test_native_enum_usage_still_works_on_php_81(): void {
		if ( PHP_VERSION_ID < 80100 ) {
			$this->assertFalse( defined( EMode::class . '::PROD' ), 'PHP 8.0 不可把 EMode::PROD 定義成字串，否則比較會永遠不成立' );
			return;
		}
		$this->assertTrue( enum_exists( EMode::class ) );
		$this->assertSame( EMode::PROD(), EMode::PROD );
		$this->assertSame( 'PROD', EMode::PROD->value );
		$this->assertSame( 3, EUseTokenType::FORCE_BIND->value );
		$this->assertSame( 1, ECreditTokenType::MEMBER->value );
		$this->assertSame( EOrderStatus::PENDING, EOrderStatus::from( 'pending' ) );
		$this->assertTrue( EMode::PROD instanceof BackedEnum );
	}

	/** 外掛標頭要宣告最低 PHP 版本，WordPress 才會擋下不支援的網站 */
	public function test_plugin_header_requires_php_80(): void {
		$data = get_file_data( $this->root() . 'woomp.php', [ 'php' => 'Requires PHP' ] );
		$this->assertSame( '8.0', $data['php'] );
	}
}
