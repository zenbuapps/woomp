<?php

declare( strict_types = 1 );

namespace J7\Payuni\Shared\Enums;

if ( \PHP_VERSION_ID >= 80100 ) {
    // 原生 enum 放在另一個檔案：PHP 8.0 只要讀到 enum 語法就會整頁錯誤。
    require_once \dirname( __DIR__, 3 ) . '/enums-php81/ECreditTokenType.php';
} else {
    /**
     * 信用卡 Token 紀錄類型，預設為會員。
     *
     * PHP 8.0 的替代類別，用法與限制見 BackedEnumPolyfill。
     */
    final class ECreditTokenType extends BackedEnumPolyfill {

        protected const CASES = [
            'MEMBER' => 1,
            'MERCHANT' => 2,
        ];

        public static function MEMBER(): self {
            return self::from( 1 );
        }

        public static function MERCHANT(): self {
            return self::from( 2 );
        }
    }
}
