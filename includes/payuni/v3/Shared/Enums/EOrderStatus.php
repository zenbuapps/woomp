<?php

declare( strict_types = 1 );

namespace J7\Payuni\Shared\Enums;

if ( \PHP_VERSION_ID >= 80100 ) {
    // 原生 enum 放在另一個檔案：PHP 8.0 只要讀到 enum 語法就會整頁錯誤。
    require_once \dirname( __DIR__, 3 ) . '/enums-php81/EOrderStatus.php';
} else {
    /**
     * 訂單狀態
     *
     * PHP 8.0 的替代類別，用法與限制見 BackedEnumPolyfill。
     */
    final class EOrderStatus extends BackedEnumPolyfill {

        protected const CASES = [
            'PROCESSING' => 'processing',
            'PENDING' => 'pending',
            'COMPLETED' => 'completed',
            'ON_HOLD' => 'on-hold',
            'CANCELLED' => 'cancelled',
            'REFUNDED' => 'refunded',
            'FAILED' => 'failed',
            'CHECKOUT_DRAFT' => 'checkout-draft',
        ];

        public static function PROCESSING(): self {
            return self::from( 'processing' );
        }

        public static function PENDING(): self {
            return self::from( 'pending' );
        }

        public static function COMPLETED(): self {
            return self::from( 'completed' );
        }

        public static function ON_HOLD(): self {
            return self::from( 'on-hold' );
        }

        public static function CANCELLED(): self {
            return self::from( 'cancelled' );
        }

        public static function REFUNDED(): self {
            return self::from( 'refunded' );
        }

        public static function FAILED(): self {
            return self::from( 'failed' );
        }

        public static function CHECKOUT_DRAFT(): self {
            return self::from( 'checkout-draft' );
        }

        /** 取代 from */
        public static function parse( string $value ): self {
            if ( \str_starts_with( $value, 'wc-' ) ) {
                $value = \substr( $value, 3 );
            }
            return self::from( $value );
        }

        /** 取代 tryFrom */
        public static function tryParse( string $value ): self {
            if ( \str_starts_with( $value, 'wc-' ) ) {
                $value = \substr( $value, 3 );
            }
            return self::tryFrom( $value );
        }

        /** @return string 取得值 */
        public function value( bool $prefix = false ): string {
            return $prefix ? "wc-{$this->value}" : $this->value;
        }
    }
}
