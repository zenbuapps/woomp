<?php

declare( strict_types = 1 );

namespace J7\Payuni\Shared\Enums;

if ( \PHP_VERSION_ID >= 80100 ) {
    // 原生 enum 放在另一個檔案：PHP 8.0 只要讀到 enum 語法就會整頁錯誤。
    require_once \dirname( __DIR__, 3 ) . '/enums-php81/EUseTokenType.php';
} else {
    /**
     * 信用卡 Token 類型
     * 如需使用信用卡 Token 交易
     *
     * PHP 8.0 的替代類別，用法與限制見 BackedEnumPolyfill。
     */
    final class EUseTokenType extends BackedEnumPolyfill {

        protected const CASES = [
            'OPTIONAL_BIND' => 1,
            'REMEMBER_CARD' => 2,
            'FORCE_BIND' => 3,
        ];

        public static function OPTIONAL_BIND(): self {
            return self::from( 1 );
        }

        public static function REMEMBER_CARD(): self {
            return self::from( 2 );
        }

        public static function FORCE_BIND(): self {
            return self::from( 3 );
        }
    }
}
