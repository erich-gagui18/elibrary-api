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

    // ---- AI assistant: usage limits and scope (enforced by the backend) ----
    'ai' => [
        // Questions per day. 0 = unlimited. Failed requests (AI service down) never count.
        'guest_daily_limit'  => (int) env('AI_GUEST_DAILY_LIMIT', 5),
        'member_daily_limit' => (int) env('AI_MEMBER_DAILY_LIMIT', 30),
        'admin_daily_limit'  => (int) env('AI_ADMIN_DAILY_LIMIT', 100),

        // Extra cap per network address for guests, so a new guest session cannot reset the count.
        // 0 = off. Turn it on only after checking that $request->ip() shows the real visitor
        // address behind Wasmer's proxy (otherwise every guest would share one counter).
        'guest_ip_daily_limit' => (int) env('AI_GUEST_IP_DAILY_LIMIT', 0),

        // The day starts and ends at midnight in this timezone (the limit resets then).
        'timezone' => env('AI_LIMIT_TIMEZONE', 'Asia/Manila'),

        // Longest single question, in characters (shorter questions are cheaper and harder to abuse).
        'max_question_chars' => (int) env('AI_MAX_QUESTION_CHARS', 500),
    ],
];
