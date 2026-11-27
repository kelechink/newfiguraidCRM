<?php

// Figuraid mailboxes the system reads (IMAP) and replies from (SMTP).
// Passwords live only in the server .env. A mailbox without a password is simply not checked.
// Mailboxes on another server: set MAILBOX_<NAME>_HOST (and _PORT / _USERNAME if different); otherwise MAILBOX_HOST is used.
return [
    'host' => env('MAILBOX_HOST', 'mail.figuraid.com'),
    'port' => (int) env('MAILBOX_PORT', 993),
    'encryption' => env('MAILBOX_ENCRYPTION', 'ssl'),
    'validate_cert' => (bool) env('MAILBOX_VALIDATE_CERT', true),

    'boxes' => [
        'rates' => [
            'address' => env('MAILBOX_RATES', 'rates@figuraid.com'),
            'aliases' => ['rate@figuraid.com'],
            'password' => env('MAILBOX_RATES_PASSWORD'),
            'host' => env('MAILBOX_RATES_HOST'), 'port' => env('MAILBOX_RATES_PORT'), 'username' => env('MAILBOX_RATES_USERNAME'),
            'unit' => 'TELECOM', 'category' => 'rates', 'priority' => 'normal',
            'purpose' => 'Vendor rate sheets: imported automatically, prices and contacts updated',
        ],
        'noc' => [
            'address' => env('MAILBOX_NOC', 'noc@figuraid.com'),
            'password' => env('MAILBOX_NOC_PASSWORD'),
            'host' => env('MAILBOX_NOC_HOST'), 'port' => env('MAILBOX_NOC_PORT'), 'username' => env('MAILBOX_NOC_USERNAME'),
            'unit' => 'TELECOM', 'category' => 'support', 'priority' => 'high',
            'purpose' => 'Network operations: faults, tests, route issues',
        ],
        'sales' => [
            'address' => env('MAILBOX_SALES', 'sales@figuraid.com'),
            'password' => env('MAILBOX_SALES_PASSWORD'),
            'host' => env('MAILBOX_SALES_HOST'), 'port' => env('MAILBOX_SALES_PORT'), 'username' => env('MAILBOX_SALES_USERNAME'),
            'unit' => 'TELECOM', 'category' => 'sales', 'priority' => 'normal',
            'purpose' => 'New business and quotes',
        ],
        'billing' => [
            'address' => env('MAILBOX_BILLING', 'billing@figuraid.com'),
            'password' => env('MAILBOX_BILLING_PASSWORD'),
            'host' => env('MAILBOX_BILLING_HOST'), 'port' => env('MAILBOX_BILLING_PORT'), 'username' => env('MAILBOX_BILLING_USERNAME'),
            'unit' => 'TELECOM', 'category' => 'billing', 'priority' => 'normal', 'notify' => ['finance'],
            'purpose' => 'Invoices, statements, payments and disputes',
        ],
        'info' => [
            'address' => env('MAILBOX_INFO', 'info@figuraid.com'),
            'password' => env('MAILBOX_INFO_PASSWORD'),
            'host' => env('MAILBOX_INFO_HOST'), 'port' => env('MAILBOX_INFO_PORT'), 'username' => env('MAILBOX_INFO_USERNAME'),
            'unit' => 'TELECOM', 'category' => null, 'priority' => 'normal',
            'purpose' => 'General enquiries (Ada classifies them)',
        ],
    ],

    // Which address sends what
    'send_as' => [
        'invoices' => env('MAILBOX_BILLING', 'billing@figuraid.com'),
        'broadcasts' => env('MAILBOX_RATES', 'rates@figuraid.com'),
        'campaigns' => env('MAILBOX_SALES', 'sales@figuraid.com'),
        'system' => env('MAILBOX_INFO', 'info@figuraid.com'),
    ],
];
