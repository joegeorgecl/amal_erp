<?php

// What every new company starts with. Customers can change or extend all of it.
return [
    'timezones' => ['SA' => 'Asia/Riyadh', 'AE' => 'Asia/Dubai', 'BH' => 'Asia/Bahrain', 'KW' => 'Asia/Kuwait', 'OM' => 'Asia/Muscat', 'QA' => 'Asia/Qatar', 'IN' => 'Asia/Kolkata'],

    'currencies' => ['SA' => 'SAR', 'AE' => 'AED', 'BH' => 'BHD', 'KW' => 'KWD', 'OM' => 'OMR', 'QA' => 'QAR'],

    'tax_groups' => [
        'SA' => [
            ['VAT 15%', 'ضريبة القيمة المضافة 15%', 15, 'S', null],
            ['Zero Rated', 'خاضع لنسبة الصفر', 0, 'Z', 'Zero-rated supply'],
            ['VAT Exempt', 'معفى من الضريبة', 0, 'E', 'Exempt supply'],
        ],
        'AE' => [['VAT 5%', 'ضريبة القيمة المضافة 5%', 5, 'S', null], ['Zero Rated', 'خاضع لنسبة الصفر', 0, 'Z', 'Zero-rated supply']],
        'OM' => [['VAT 5%', 'ضريبة القيمة المضافة 5%', 5, 'S', null], ['Zero Rated', 'خاضع لنسبة الصفر', 0, 'Z', 'Zero-rated supply']],
        'BH' => [['VAT 10%', 'ضريبة القيمة المضافة 10%', 10, 'S', null], ['Zero Rated', 'خاضع لنسبة الصفر', 0, 'Z', 'Zero-rated supply']],
        '*' => [['No Tax', 'بدون ضريبة', 0, 'O', 'Outside the scope of tax']],
    ],

    // group => [arabic, [code, name, arabic, factor, allows decimals]]
    'units' => [
        'Quantity' => ['الكمية', [['PCS', 'Piece', 'قطعة', 1, false], ['DZN', 'Dozen', 'درزن', 12, false], ['PKT', 'Packet', 'باكيت', null, false], ['BOX', 'Box', 'صندوق', null, false], ['CTN', 'Carton', 'كرتون', null, false]]],
        'Weight' => ['الوزن', [['KG', 'Kilogram', 'كيلوغرام', 1, true], ['G', 'Gram', 'غرام', 0.001, false]]],
        'Volume' => ['الحجم', [['L', 'Litre', 'لتر', 1, true], ['ML', 'Millilitre', 'مليلتر', 0.001, false]]],
        'Length' => ['الطول', [['M', 'Metre', 'متر', 1, true], ['CM', 'Centimetre', 'سنتيمتر', 0.01, false]]],
    ],

    // code, name, arabic, type, parent code, is group, system key
    'accounts' => [
        ['1000', 'Assets', 'الأصول', 'asset', null, true, null],
        ['1100', 'Cash and Bank', 'النقد والبنوك', 'asset', '1000', true, null],
        ['1110', 'Cash on Hand', 'النقد في الصندوق', 'asset', '1100', false, 'cash'],
        ['1120', 'Bank Account', 'الحساب البنكي', 'asset', '1100', false, 'bank'],
        ['1130', 'Card Payments Clearing', 'تسوية مدفوعات البطاقات', 'asset', '1100', false, 'card_clearing'],
        ['1200', 'Receivables', 'الذمم المدينة', 'asset', '1000', true, null],
        ['1210', 'Accounts Receivable', 'العملاء', 'asset', '1200', false, 'accounts_receivable'],
        ['1220', 'VAT on Purchases', 'ضريبة المدخلات', 'asset', '1200', false, 'vat_input'],
        ['1300', 'Inventory', 'المخزون', 'asset', '1000', true, null],
        ['1310', 'Merchandise Inventory', 'مخزون البضائع', 'asset', '1300', false, 'inventory'],
        ['1320', 'Goods in Transit', 'بضائع في الطريق', 'asset', '1300', false, 'goods_in_transit'],
        ['1330', 'Goods Delivered Not Invoiced', 'بضائع مسلمة غير مفوترة', 'asset', '1300', false, 'goods_delivered'],
        ['1500', 'Fixed Assets', 'الأصول الثابتة', 'asset', '1000', true, null],
        ['1510', 'Furniture and Equipment', 'الأثاث والمعدات', 'asset', '1500', false, null],
        ['1590', 'Accumulated Depreciation', 'مجمع الإهلاك', 'asset', '1500', false, null],
        ['2000', 'Liabilities', 'الالتزامات', 'liability', null, true, null],
        ['2110', 'Accounts Payable', 'الموردون', 'liability', '2000', false, 'accounts_payable'],
        ['2120', 'VAT on Sales', 'ضريبة المخرجات', 'liability', '2000', false, 'vat_output'],
        ['2130', 'Goods Received Not Invoiced', 'بضائع مستلمة غير مفوترة', 'liability', '2000', false, 'goods_received'],
        ['2140', 'Salaries Payable', 'الرواتب المستحقة', 'liability', '2000', false, null],
        ['3000', 'Equity', 'حقوق الملكية', 'equity', null, true, null],
        ['3100', 'Owner Capital', 'رأس المال', 'equity', '3000', false, null],
        ['3200', 'Retained Earnings', 'الأرباح المبقاة', 'equity', '3000', false, 'retained_earnings'],
        ['3300', 'Opening Balances', 'الأرصدة الافتتاحية', 'equity', '3000', false, 'opening_balance'],
        ['3400', 'Owner Drawings', 'مسحوبات المالك', 'equity', '3000', false, null],
        ['4000', 'Income', 'الإيرادات', 'income', null, true, null],
        ['4100', 'Sales', 'المبيعات', 'income', '4000', false, 'sales'],
        ['4200', 'Sales Returns', 'مردودات المبيعات', 'income', '4000', false, 'sales_returns'],
        ['4300', 'Sales Discounts', 'خصومات المبيعات', 'income', '4000', false, 'sales_discount'],
        ['4900', 'Other Income', 'إيرادات أخرى', 'income', '4000', false, null],
        ['5000', 'Expenses', 'المصروفات', 'expense', null, true, null],
        ['5100', 'Cost of Goods Sold', 'تكلفة البضاعة المباعة', 'expense', '5000', false, 'cost_of_goods_sold'],
        ['5200', 'Stock Losses and Adjustments', 'خسائر وتسويات المخزون', 'expense', '5000', false, 'inventory_adjustment'],
        ['5300', 'Rounding Differences', 'فروق التقريب', 'expense', '5000', false, 'rounding'],
        ['5400', 'Cash Over or Short', 'زيادة أو عجز النقد', 'expense', '5000', false, 'cash_difference'],
        ['6100', 'Rent', 'الإيجار', 'expense', '5000', false, null],
        ['6200', 'Salaries', 'الرواتب', 'expense', '5000', false, null],
        ['6300', 'Utilities', 'المرافق', 'expense', '5000', false, null],
        ['6400', 'Maintenance', 'الصيانة', 'expense', '5000', false, null],
        ['6500', 'Supplies', 'المستلزمات', 'expense', '5000', false, null],
        ['6600', 'Bank Charges', 'الرسوم البنكية', 'expense', '5000', false, null],
        ['6900', 'Other Expenses', 'مصروفات أخرى', 'expense', '5000', false, null],
    ],
];
