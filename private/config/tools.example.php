<?php
declare(strict_types=1);

return [
    'tools_enabled' => true,
    'rag_enabled' => false,
    'document_python' => '', // Set to the absolute path of your document-worker Python.
    'native_pdf_models' => [], // Add model IDs only if the provider supports native PDF input.
    'account_key_file' => dirname(__DIR__) . '/storage/account-encryption.key',
    // 'rag_python' => '/absolute/path/to/rag-venv/bin/python',
];
