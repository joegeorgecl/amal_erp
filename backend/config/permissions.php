<?php

// The catalogue of permissions a role can contain, grouped by module for the role editor.
return [
    'catalogue' => [
        'companies' => ['companies.view', 'companies.manage'],
        'branches' => ['branches.view', 'branches.manage'],
        'employees' => ['employees.view', 'employees.manage', 'employees.assign_roles'],
        'roles' => ['roles.view', 'roles.manage'],
        'audit' => ['audit.view'],
        'settings' => ['settings.manage'],
        'products' => ['products.view', 'products.manage'],
        'customers' => ['customers.view', 'customers.manage'],
        'suppliers' => ['suppliers.view', 'suppliers.manage'],
        'sales' => [
            'sales.view', 'sales.view_own', 'sales.create', 'sales.hold', 'sales.payment.create', 'sales.return',
            'sales.discount.override', 'sales.refund.approve', 'receipts.print', 'registers.operate', 'sales.invoice', 'sales.receive_payment',
            'sales.quote', 'sales.deliver',
        ],
        'purchases' => ['purchases.request', 'purchases.view', 'purchases.manage', 'purchases.approve', 'purchases.pay'],
        'inventory' => ['inventory.view', 'inventory.adjust', 'inventory.adjust.approve', 'inventory.transfer'],
        'expenses' => ['expenses.view', 'expenses.manage'],
        'accounting' => ['accounting.view', 'accounting.manage', 'accounting.journal.post'],
        'reports' => ['reports.branch.view', 'reports.company.view', 'reports.export'],
    ],

    // Starter roles copied into each new tenant, which can edit them or add its own. '*' means everything.
    'starter_roles' => [
        'Company Administrator' => ['*'],
        'Branch Manager' => [
            'branches.view', 'employees.view', 'sales.view', 'sales.create', 'sales.hold', 'sales.payment.create',
            'sales.return', 'sales.discount.override', 'receipts.print', 'registers.operate', 'sales.invoice', 'sales.receive_payment',
            'sales.quote', 'sales.deliver', 'products.view',
            'customers.view', 'customers.manage', 'inventory.view', 'inventory.transfer', 'purchases.request', 'expenses.view', 'expenses.manage', 'reports.branch.view',
        ],
        'Cashier' => [
            'sales.view_own', 'sales.create', 'sales.hold', 'sales.payment.create', 'receipts.print',
            'registers.operate', 'products.view', 'customers.view',
        ],
        'Accountant' => [
            'accounting.view', 'accounting.manage', 'accounting.journal.post', 'expenses.view', 'expenses.manage', 'sales.view', 'sales.receive_payment', 'purchases.view', 'purchases.pay',
            'reports.company.view', 'reports.export',
        ],
        'Inventory Manager' => [
            'products.view', 'inventory.view', 'inventory.adjust', 'inventory.transfer', 'purchases.request', 'purchases.view',
            'purchases.manage', 'suppliers.view', 'sales.deliver',
        ],
        'Sales Executive' => ['sales.view', 'sales.create', 'sales.quote', 'sales.invoice', 'receipts.print', 'customers.view', 'customers.manage', 'products.view'],
    ],
];
