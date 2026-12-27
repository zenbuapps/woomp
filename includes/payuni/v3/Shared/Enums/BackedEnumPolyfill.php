<?php

declare( strict_types = 1 );

namespace J7\Payuni\Shared\Enums;

/**
 * PHP 8.0 沒有 enum，用這個類別模擬（只有 PHP 8.0 會載入，PHP 8.1 以上用 includes/payuni/enums-php81/ 的原生 enum）。
 *
 * 與原生 enum 相同：每個項目只有一個實例（可用 === 與 match 比較）、->name、->value、from()、tryFrom()、cases()、
 * json_encode() 輸出值、不可修改、不可複製。
 *
 * 做不到的：PHP 8.0 的類別常數不能存放物件，所以 EMode::PROD 在 PHP 8.0 不存在。刻意不定義成字串，
 * 否則 $mode === EMode::PROD 會永遠不成立，把正式環境當成測試環境。要相容 PHP 8.0 請寫 EMode::PROD()。
 *
 * @property-read string     $name  項目名稱
 * @property-read int|string $value 項目的值
 */
abstract class BackedEnumPolyfill implements \JsonSerializable {

    /** @var array<string, int|string> 項目名稱 => 值，由子類別定義 */
    protected const CASES = [];

    /** @var array<class-string, static[]> 每個類別的所有項目 */
    private static array $instances = [];

    /** @var array{name: string, value: int|string} */
    private array $props;

    final private function __construct( string $name, int|string $value ) {
        $this->props = [
            'name'  => $name,
            'value' => $value,
        ];
    }

    /** @return static[] 所有項目 */
    final public static function cases(): array {
        if ( ! isset( self::$instances[ static::class ] ) ) {
            self::$instances[ static::class ] = [];
            foreach ( static::CASES as $name => $value ) {
                self::$instances[ static::class ][] = new static( $name, $value );
            }
        }
        return self::$instances[ static::class ];
    }

    /** 依值取得項目，找不到時丟出 ValueError */
    final public static function from( int|string $value ): static {
        return static::tryFrom( $value )
            ?? throw new \ValueError( \sprintf( '%s is not a valid backing value for enum "%s"', \is_int( $value ) ? $value : "\"{$value}\"", static::class ) );
    }

    /** 依值取得項目，找不到時回傳 null */
    final public static function tryFrom( int|string $value ): ?static {
        foreach ( static::cases() as $case ) {
            if ( (string) $case->props['value'] === (string) $value ) {
                return $case;
            }
        }
        return null;
    }

    final public function __get( string $key ): int|string|null {
        if ( ! isset( $this->props[ $key ] ) ) {
            \trigger_error( \sprintf( 'Undefined property: %s::$%s', static::class, $key ), \E_USER_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error, WordPress.Security.EscapeOutput.OutputNotEscaped
        }
        return $this->props[ $key ] ?? null;
    }

    final public function __isset( string $key ): bool {
        return isset( $this->props[ $key ] );
    }

    final public function __set( string $key, mixed $value ): void {
        throw new \Error( \sprintf( 'Cannot modify readonly property %s::$%s', static::class, $key ) );
    }

    final public function jsonSerialize(): int|string {
        return $this->props['value'];
    }

    /** 還原後會變成另一個實例，=== 會不成立，所以不允許序列化 */
    final public function __serialize(): array {
        throw new \Exception( \sprintf( 'Serialization of \'%s\' is not allowed', static::class ) );
    }

    private function __clone() {}
}
