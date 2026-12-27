<?php
/**
 * PHP 8.1 以上使用的原生 enum。PHP 8.0 讀不懂 enum 語法，只能由 v3/Shared/Enums/ 的同名檔案在確認版本後載入，
 * 不可直接 require。PHP 8.0 的替代類別在同名檔案裡，新增或修改 case、方法時兩邊都要改。
 */

declare( strict_types = 1 );

namespace J7\Payuni\Shared\Enums;


enum EMode:string {
    case TEST = 'TEST';
    case PROD = 'PROD';
    
    /** API URL */
    public function base_api_url():string {
        return match($this) {
            self::TEST => "https://sandbox-api.payuni.com.tw/api",
            self::PROD => "https://api.payuni.com.tw/api",
        };
    }

    // 與 case 同名的方法：外掛內部一律用這種寫法取得項目，PHP 8.0 的替代類別也有。
    public static function TEST(): self {
        return self::TEST;
    }

    public static function PROD(): self {
        return self::PROD;
    }
}
