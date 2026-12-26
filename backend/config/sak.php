<?php

return [
    // Privileged roles must enrol an authenticator app before they can do anything else.
    'enforce_two_factor' => (bool) env('SAK_ENFORCE_TWO_FACTOR', true),

    // Used only by the demo seeder, which refuses to run in production.
    'demo_password' => env('SAK_DEMO_PASSWORD'),

    // Shared with the host of the screens when they are not served by this server. Empty means no other host is trusted.
    'proxy_key' => env('SAK_PROXY_KEY'),

    // How close to a business, in metres, a consultant must be to check in without giving a reason.
    'check_in_radius' => (int) env('SAK_CHECK_IN_RADIUS', 150),

    // Printed at the top of quotations. Leave any of them empty to leave it out.
    'company' => ['address' => env('SAK_COMPANY_ADDRESS'), 'phone' => env('SAK_COMPANY_PHONE'), 'email' => env('SAK_COMPANY_EMAIL'), 'pin' => env('SAK_COMPANY_PIN') ? 'KRA PIN '.env('SAK_COMPANY_PIN') : null],

    'document_categories' => ['client_contract', 'proposal', 'business_assessment', 'consultant_agreement',
        'project_report', 'sop', 'training_material', 'invoice', 'recruitment_document', 'certificate',
        'business_plan', 'cv', 'identification', 'tax_compliance', 'deliverable', 'visit_report', 'finance_record', 'other'],

    'upload_mimes' => 'pdf,doc,docx,xls,xlsx,ppt,pptx,csv,txt,jpg,jpeg,png,webp,zip',
    'upload_max_kb' => 20480,
];
