<?php
/**
 * PHP 8.1 以上使用的原生 enum。PHP 8.0 讀不懂 enum 語法，只能由 v3/Shared/Enums/ 的同名檔案在確認版本後載入，
 * 不可直接 require。PHP 8.0 的替代類別在同名檔案裡，新增或修改 case、方法時兩邊都要改。
 */

declare( strict_types = 1 );

namespace J7\Payuni\Shared\Enums;

/**
 * 信用卡 Token 紀錄類型，預設為會員。
 */
enum ECreditTokenType:int {
    /** 會員: 會員旗下所有商店代號共用此Token */
    case MEMBER  = 1;
    
    /** 商店: 僅限於首次交易商店代號可使用此Token */
    case MERCHANT  = 2;

    // 與 case 同名的方法：外掛內部一律用這種寫法取得項目，PHP 8.0 的替代類別也有。
    public static function MEMBER(): self {
        return self::MEMBER;
    }

    public static function MERCHANT(): self {
        return self::MERCHANT;
    }
}
