<?php

return [
    // Backend-enforced download limits (exam rules: guest 5, registered 10).
    'guest_download_limit'  => (int) env('GUEST_DOWNLOAD_LIMIT', 5),
    'member_download_limit' => (int) env('MEMBER_DOWNLOAD_LIMIT', 10),

    // When true, members must confirm their email (through Firebase) before saving books or
    // downloading. Keep false until the Firebase project is set up; turn it off again if
    // anything goes wrong on demo day. Admins are never blocked.
    'require_email_verification' => (bool) env('REQUIRE_EMAIL_VERIFICATION', false),

    // Check that the book's text can be loaded before authorizing a download (the PDF is built from it).
    'verify_download_url' => (bool) env('VERIFY_DOWNLOAD_URL', true),

    // Where the reader looks for a book's plain text, in order. Add or remove hosts in .env
    // (comma separated) if one is down. The first host is Project Gutenberg itself; the others
    // are its official mirrors, which keep the same files in the same folder layout.
    'gutenberg_mirrors' => array_filter(array_map('trim', explode(',', env(
        'GUTENBERG_MIRRORS',
        'https://aleph.gutenberg.org,https://gutenberg.pglaf.org'
    )))),
];