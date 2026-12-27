<?php

declare( strict_types = 1 );

namespace J7\Payuni\Shared\Enums;

if ( \PHP_VERSION_ID >= 80100 ) {
    // 原生 enum 放在另一個檔案：PHP 8.0 只要讀到 enum 語法就會整頁錯誤。
    require_once \dirname( __DIR__, 3 ) . '/enums-php81/EMode.php';
} else {
    /**
     * 金流環境：測試／正式
     *
     * PHP 8.0 的替代類別，用法與限制見 BackedEnumPolyfill。
     */
    final class EMode extends BackedEnumPolyfill {

        protected const CASES = [
            'TEST' => 'TEST',
            'PROD' => 'PROD',
        ];

        public static function TEST(): self {
            return self::from( 'TEST' );
        }

        public static function PROD(): self {
            return self::from( 'PROD' );
        }

        /** API URL */
        public function base_api_url(): string {
            return match ( $this ) {
                self::TEST() => 'https://sandbox-api.payuni.com.tw/api',
                self::PROD() => 'https://api.payuni.com.tw/api',
            };
        }
    }
}
