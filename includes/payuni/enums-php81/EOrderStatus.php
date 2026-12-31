<?php
/**
 * PHP 8.1 以上使用的原生 enum。PHP 8.0 讀不懂 enum 語法，只能由 v3/Shared/Enums/ 的同名檔案在確認版本後載入，
 * 不可直接 require。PHP 8.0 的替代類別在同名檔案裡，新增或修改 case、方法時兩邊都要改。
 */

declare( strict_types = 1 );

namespace J7\Payuni\Shared\Enums;

enum EOrderStatus :string{
    case PROCESSING = 'processing';
    case PENDING = 'pending';
    case COMPLETED = 'completed';
    case ON_HOLD = 'on-hold';
    case CANCELLED = 'cancelled';
    case REFUNDED = 'refunded';
    case FAILED = 'failed';
    case CHECKOUT_DRAFT = 'checkout-draft';
    
    
    /** 取代 from */
    public static function parse(string $value): self{
        if(\str_starts_with($value, 'wc-')){
            $value = \substr($value, 3);
        }
        return self::from($value);
    }
    
    /** 取代 tryFrom */
    public static function tryParse(string $value): self{
        if(\str_starts_with($value, 'wc-')){
            $value = \substr($value, 3);
        }
        return self::tryFrom($value);
    }
    
    /** @return string 取得值 */
    public function value( bool $prefix = false  ):string {
        return $prefix ? "wc-{$this->value}" : $this->value;
    }

    // 與 case 同名的方法：外掛內部一律用這種寫法取得項目，PHP 8.0 的替代類別也有。
    public static function PROCESSING(): self {
        return self::PROCESSING;
    }

    public static function PENDING(): self {
        return self::PENDING;
    }

    public static function COMPLETED(): self {
        return self::COMPLETED;
    }

    public static function ON_HOLD(): self {
        return self::ON_HOLD;
    }

    public static function CANCELLED(): self {
        return self::CANCELLED;
    }

    public static function REFUNDED(): self {
        return self::REFUNDED;
    }

    public static function FAILED(): self {
        return self::FAILED;
    }

    public static function CHECKOUT_DRAFT(): self {
        return self::CHECKOUT_DRAFT;
    }
}
