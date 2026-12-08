<?php

// Huisstijl van het beheerpaneel; de gemeente-eigen waarden staan alleen in .env.
// Primary en secondary moeten een andere tint hebben: de categorie-labels gebruiken ze om zich te onderscheiden.
// `?:` in plaats van een env()-default: een lege regel in .env (BRAND_LOGO=) geeft anders ''.
return [
    'name' => env('BRAND_NAME') ?: 'Vergunwijzer',
    'primary_color' => env('BRAND_PRIMARY_COLOR') ?: '#2563eb',
    'secondary_color' => env('BRAND_SECONDARY_COLOR') ?: '#d97706',
    'logo' => env('BRAND_LOGO') ?: '/images/logo.svg',
    'favicon' => env('BRAND_FAVICON') ?: '/images/logo.svg',
];
