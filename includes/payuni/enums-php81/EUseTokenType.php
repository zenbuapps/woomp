<?php
/**
 * PHP 8.1 以上使用的原生 enum。PHP 8.0 讀不懂 enum 語法，只能由 v3/Shared/Enums/ 的同名檔案在確認版本後載入，
 * 不可直接 require。PHP 8.0 的替代類別在同名檔案裡，新增或修改 case、方法時兩邊都要改。
 */

declare( strict_types = 1 );

namespace J7\Payuni\Shared\Enums;

/**
 * 信用卡 Token 類型
 * 如需使用信用卡 Token 交易
 */
enum EUseTokenType:int {
    /** 約定信用卡，至付款頁面時消費者可自行取消約定 */
    case OPTIONAL_BIND  = 1;
    
    /** 記憶卡號功能，預設為記憶卡號+到期日 */
    case REMEMBER_CARD  = 2;
    
    /** 強制約定信用卡，消費者無法取消 */
    case FORCE_BIND  = 3;

    // 與 case 同名的方法：外掛內部一律用這種寫法取得項目，PHP 8.0 的替代類別也有。
    public static function OPTIONAL_BIND(): self {
        return self::OPTIONAL_BIND;
    }

    public static function REMEMBER_CARD(): self {
        return self::REMEMBER_CARD;
    }

    public static function FORCE_BIND(): self {
        return self::FORCE_BIND;
    }
}
