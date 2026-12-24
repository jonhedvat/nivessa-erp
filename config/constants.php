<?php

return [
    
     /*
    |--------------------------------------------------------------------------
    | App Constants
    |--------------------------------------------------------------------------
    |List of all constants for the app
    */

    'langs' => [
        'en' => ['full_name' => 'English', 'short_name' => 'English'],
        'es' => ['full_name' => 'Spanish - Español', 'short_name' => 'Spanish'],
        'sq' => ['full_name' => 'Albanian - Shqip', 'short_name' => 'Albanian'],
        'hi' => ['full_name' => 'Hindi - हिंदी', 'short_name' => 'Hindi'],
        'nl' => ['full_name' => 'Dutch', 'short_name' => 'Dutch'],
        'fr' => ['full_name' => 'French - Français', 'short_name' => 'French'],
        'de' => ['full_name' => 'German - Deutsch', 'short_name' => 'German'],
        'ar' => ['full_name' => 'Arabic - العَرَبِيَّة', 'short_name' => 'Arabic'],
        'tr' => ['full_name' => 'Turkish - Türkçe', 'short_name' => 'Turkish'],
        'id' => ['full_name' => 'Indonesian', 'short_name' => 'Indonesian'],
        'ps' => ['full_name' => 'Pashto', 'short_name' => 'Pashto'],
        'pt' => ['full_name' => 'Portuguese', 'short_name' => 'Portuguese'],
        'vi' => ['full_name' => 'Vietnamese', 'short_name' => 'Vietnamese'],
        'ce' => ['full_name' => 'Chinese', 'short_name' => ''],
        'ro' => ['full_name' => 'Romanian', 'short_name' => ''],
        'lo' => ['full_name' => 'Lao', 'short_name' => '']
    ],
    'langs_rtl' => ['ar'],
    'non_utf8_languages' => ['ar', 'hi', 'ps'],
    
    'document_size_limit' => '5000000', //in Bytes,
    'image_size_limit' => '5000000', //in Bytes

    'asset_version' => 931,

    // Where customers send Zelle / Venmo at the register (POS More menu).
    // Empty = the popup says to ask Sarah or Jon.
    'pos_pay_to' => [
        'zelle' => '732-996-3224',
        'venmo' => '@nivessa',
    ],

    // Locked reason list for issuing store credit from a customer account.
    // Cashiers must pick one (see ContactController@updateStoreCredit — reason
    // is required and validated against these keys). 'collection_purchase' is
    // special: it is NOT applied here; it routes the cashier to the
    // Buy From Customer form, which issues the credit against itemized stock.
    // Keys are stored; values are shown in the dropdown and audit trail.
    'store_credit_reasons' => [
        'return'              => 'Return',
        'unsatisfying'        => 'Very unsatisfying experience',
        'broken_media'        => 'Broken media / missing',
        'collection_purchase' => 'Collection purchase with credit',
    ],

    // nivessa.com bridge — the website still captures RSVPs + preorders; the
    // ERP reads/manages them through /api/v1/erp/* using this shared key.
    // Key is read ONLY from .env (set the SAME value as ERP_API_KEY on the
    // website box); blank => the ERP shows "bridge not configured".
    'nivessa_api'  => env('NIVESSA_API', 'https://nivessa.com/api/v1'),
    'erp_api_key'  => env('ERP_API_KEY', ''),

    'disable_purchase_in_other_currency' => true,
    
    'iraqi_selling_price_adjustment' => false,

    //currency_precision & quantity_precision moved to business settings

    'product_img_path' => 'img',

    'enable_sell_in_diff_currency' => false,
    'currency_exchange_rate' => 1,
    'orders_refresh_interval' => 600, //Auto refresh interval on Kitchen and Orders page in seconds,

    'default_date_format' => 'm/d/Y', //Default date format to be used if session is not set. All valid formats can be found on https://www.php.net/manual/en/function.date.php
    
    'new_notification_count_interval' => 60, //Interval to check for new notifications in seconds;Default is 60sec
    
    'administrator_usernames' => env('ADMINISTRATOR_USERNAMES'),
    // Hard off (11/15/26 audit): public signup let strangers become an Admin and
    // use the shared Claude key. Nivessa adds staff from Users, not signup.
    'allow_registration' => false,
    'app_title' => env('APP_TITLE'),
    'mpdf_temp_path' => storage_path('app/pdf'), //Temporary path used by mpdf
    
    'document_upload_mimes_types' => ['application/pdf' => '.pdf',
        'text/csv' => '.csv',
        'application/zip' => '.zip',
        'application/msword' => '.doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => '.docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => '.xlsx',
        'application/vnd.ms-excel' => '.xls',
        'image/jpeg' => '.jpeg',
        'image/jpg' => '.jpg',
        'image/png' => '.png'
        
    ], //List of MIME type: https://developer.mozilla.org/en-US/docs/Web/HTTP/Basics_of_HTTP/MIME_types/Common_types
    // Feature flags gating two version-gated reports from the upstream fork.
    // Both routes + controller methods exist and work; they were just turned
    // off by default. Enable the Sale Report (607) because Sarah uses it
    // daily. Leaving Purchase Report (606) off since it's not requested — flip
    // to true when needed.
    'show_report_606' => true,
    'show_report_607' => true,
    'whatsapp_base_url' => 'https://wa.me',
    'enable_crm_call_log' => false,
    'enable_product_bulk_edit' => true,  //Will be depreciated in future
    'enable_convert_draft_to_invoice' => false, //Experimental beta feature.
    'enable_download_pdf' => false,         //Experimental feature
    'invoice_scheme_separator' => '-',
    'show_payments_recovered_today' => false, //Displays payment recovered today table on dashboard
    'enable_b2b_marketplace' => false,
    'enable_contact_assign' => true, //Used in add/edit contacts screen
    'show_payment_type_on_contact_pay' => false
];
