<?php

declare(strict_types=1);

return [
    'payroll_company_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('EMART_PAYROLL_COMPANY_IDS', ''))))),
];
