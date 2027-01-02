<?php

return [
    // What the mobile app calls this server when someone connects to it. Anyone can read it.
    // Empty: the app shows the address alone.
    'server_name' => env('SMACKCHAT_SERVER_NAME'),

    // The Android app, for the invitation email. It is the same app for every company. The QR
    // code of this address is public/brand/play-store-qr.png: make it again if this changes.
    'play_store' => [
        'listed' => (bool) env('SMACKCHAT_PLAY_STORE', true),
        'url' => 'https://play.google.com/store/apps/details?id=com.webosolutions.smackchat',
    ],

    'standard_day_minutes' => 8 * 60,
    // Until this long after midnight a machine punch belongs to the evening before, and a
    // machine day is still open. 240 is 04:00.
    'attendance_cutoff_minutes' => 240,
    'retention_days' => (int) env('SMACKCHAT_RETENTION_DAYS', 90),
    'archive_price_cents' => (int) env('SMACKCHAT_ARCHIVE_PRICE_CENTS', 700),
    'currency' => 'usd',

    // How long audit events are kept. HR/IT usually want at least a year.
    'audit_retention_days' => (int) env('SMACKCHAT_AUDIT_RETENTION_DAYS', 365),

    // 0 keeps attendance forever. Set a number when a local rule requires the
    // records to be destroyed after a fixed number of days.
    'attendance_retention_days' => (int) env('SMACKCHAT_ATTENDANCE_RETENTION_DAYS', 0),

    // Where a company's own R2 bucket is reached. Only change it to test against another S3 server.
    'r2_endpoint' => env('SMACKCHAT_R2_ENDPOINT', 'https://{account}.r2.cloudflarestorage.com'),

    // Files in chat. This is the allowlist: what is not here is refused. `mime` is
    // what a file is stored and served as; `contents` is what its bytes must turn
    // out to be (App\Support\UploadRules), whatever it is called.
    'uploads' => [
        // How long an upload or download link works.
        'url_minutes' => 10,
        'max_bytes' => [
            'image' => 20 * 1024 * 1024,
            'video' => 20 * 1024 * 1024,
            'file' => 20 * 1024 * 1024,
        ],
        'types' => [
            'jpg' => ['kind' => 'image', 'mime' => 'image/jpeg', 'contents' => ['image/jpeg']],
            'jpeg' => ['kind' => 'image', 'mime' => 'image/jpeg', 'contents' => ['image/jpeg']],
            'png' => ['kind' => 'image', 'mime' => 'image/png', 'contents' => ['image/png']],
            'gif' => ['kind' => 'image', 'mime' => 'image/gif', 'contents' => ['image/gif']],
            'webp' => ['kind' => 'image', 'mime' => 'image/webp', 'contents' => ['image/webp']],
            'mp4' => ['kind' => 'video', 'mime' => 'video/mp4', 'contents' => ['video/mp4', 'video/x-m4v', 'video/quicktime', 'video/3gpp*']],
            'mov' => ['kind' => 'video', 'mime' => 'video/quicktime', 'contents' => ['video/quicktime', 'video/mp4', 'video/x-m4v']],
            'webm' => ['kind' => 'video', 'mime' => 'video/webm', 'contents' => ['video/webm', 'video/x-matroska']],
            'pdf' => ['kind' => 'file', 'mime' => 'application/pdf', 'contents' => ['application/pdf']],
            'txt' => ['kind' => 'file', 'mime' => 'text/plain', 'contents' => ['text/*']],
            'md' => ['kind' => 'file', 'mime' => 'text/plain', 'contents' => ['text/*']],
            'log' => ['kind' => 'file', 'mime' => 'text/plain', 'contents' => ['text/*']],
            'csv' => ['kind' => 'file', 'mime' => 'text/csv', 'contents' => ['text/*']],
            'doc' => ['kind' => 'file', 'mime' => 'application/msword', 'contents' => ['application/x-ole-storage', 'text/rtf']],
            'docx' => ['kind' => 'file', 'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'contents' => ['application/zip']],
            'xls' => ['kind' => 'file', 'mime' => 'application/vnd.ms-excel', 'contents' => ['application/x-ole-storage']],
            'xlsx' => ['kind' => 'file', 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'contents' => ['application/zip']],
            'zip' => ['kind' => 'file', 'mime' => 'application/zip', 'contents' => ['application/zip']],
        ],
    ],

    // Every file a company adds is encrypted before it is stored, in its bucket or on this server
    // (App\Support\FileCipher). What is in R2 cannot be read without a key of this server.
    'files' => [
        // Off stores new files as they are. Files that are encrypted are still opened.
        'encrypt' => (bool) env('SMACKCHAT_ENCRYPT_FILES', true),
        // The secret every file's key is drawn from: any long random text, or `base64:` and 32
        // bytes. Empty uses APP_KEY. Keep a copy of it away from this server: without it no file
        // can be opened, from a backup either.
        'key' => env('SMACKCHAT_FILES_KEY'),
        // Former secrets, separated by commas: files made with them are still opened. Those of
        // APP_PREVIOUS_KEYS count as well.
        'previous_keys' => array_values(array_filter(array_map('trim', explode(',', (string) env('SMACKCHAT_FILES_PREVIOUS_KEYS', ''))))),
    ],

    // Pictures in chat and on the feed are made smaller on this server before they are kept
    // (App\Support\PictureCompressor): same type, same size in points. Videos and documents are not.
    'pictures' => [
        'compress' => (bool) env('SMACKCHAT_COMPRESS_PICTURES', true),
        // What a JPEG is written again at. 85 is where the eye stops seeing a difference; one that
        // was written at this or below before is left alone.
        'jpeg_quality' => (int) env('SMACKCHAT_JPEG_QUALITY', 85),
        // Percent a picture has to get smaller by. Under that the one that came is kept.
        'least_saving' => 10,
        // A picture with more points than this is kept as it came: opening it takes too much memory.
        'max_pixels' => 30_000_000,
        // How hard a PNG is packed, 1 to 9. Past 6 it takes many times longer for a few percent.
        'png_level' => 6,
        // What a request may take to open a picture, when PHP's own limit is lower. A phone's photo needs about 80.
        'memory_mb' => 512,
    ],

    // The company feed takes pictures and documents, and nothing else: no video and no archive.
    // Same shape as `uploads` above.
    'feed' => [
        'max_bytes' => [
            'image' => 20 * 1024 * 1024,
            'file' => 20 * 1024 * 1024,
        ],
        'types' => [
            'jpg' => ['kind' => 'image', 'mime' => 'image/jpeg', 'contents' => ['image/jpeg']],
            'jpeg' => ['kind' => 'image', 'mime' => 'image/jpeg', 'contents' => ['image/jpeg']],
            'png' => ['kind' => 'image', 'mime' => 'image/png', 'contents' => ['image/png']],
            'gif' => ['kind' => 'image', 'mime' => 'image/gif', 'contents' => ['image/gif']],
            'webp' => ['kind' => 'image', 'mime' => 'image/webp', 'contents' => ['image/webp']],
            'pdf' => ['kind' => 'file', 'mime' => 'application/pdf', 'contents' => ['application/pdf']],
            'txt' => ['kind' => 'file', 'mime' => 'text/plain', 'contents' => ['text/*']],
            'csv' => ['kind' => 'file', 'mime' => 'text/csv', 'contents' => ['text/*']],
            'doc' => ['kind' => 'file', 'mime' => 'application/msword', 'contents' => ['application/x-ole-storage', 'text/rtf']],
            'docx' => ['kind' => 'file', 'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'contents' => ['application/zip']],
            'xls' => ['kind' => 'file', 'mime' => 'application/vnd.ms-excel', 'contents' => ['application/x-ole-storage']],
            'xlsx' => ['kind' => 'file', 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'contents' => ['application/zip']],
            'ppt' => ['kind' => 'file', 'mime' => 'application/vnd.ms-powerpoint', 'contents' => ['application/x-ole-storage']],
            'pptx' => ['kind' => 'file', 'mime' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'contents' => ['application/zip']],
        ],
        // The small copy of a picture that the app makes: its largest size and longest side.
        'thumb_bytes' => 400 * 1024,
        'thumb_side' => 1024,
        // A picture with more points than this is refused: nothing could show it.
        'max_pixels' => 50_000_000,
        // Files someone uploaded and did not post yet. With this many, nothing more is taken until some are posted or removed.
        'unsent_most' => 40,
        'unsent_hours' => 24,
        'page' => 10,
        'pins' => 3,
        // Characters a post may say, and a comment.
        'caption' => 5000,
        'comment' => 1000,
        'mentions' => 20,
        // A deleted post stays this long as a mark, so a tab that was closed meanwhile drops it too.
        'tombstone_days' => 30,
        // Posts one person can have waiting for their time, and how far ahead that time can be.
        'scheduled_most' => 20,
        'schedule_days' => 365,
        // A post whose time went by this long ago (the feed was off, the server was away) is not
        // posted by itself any more: old news would arrive as new. Its author decides.
        'schedule_grace_minutes' => 60,
    ],

    // Huddles. The free (standard) plan is one-to-one; the archive plan adds
    // group huddles. Media is peer to peer, so this is a seat cap for the mesh.
    // Off: calls are for direct messages, and no channel can be rung.
    'channel_calls' => (bool) env('SMACKCHAT_CHANNEL_CALLS', false),
    'call_group_limit' => (int) env('SMACKCHAT_CALL_GROUP_LIMIT', 8),
    'call_stale_seconds' => (int) env('SMACKCHAT_CALL_STALE_SECONDS', 120),
    // A call nobody answered ends after this many seconds (the server side of
    // the browser's 60-second "No answer").
    'call_ring_seconds' => (int) env('SMACKCHAT_CALL_RING_SECONDS', 75),

    // Comma-separated STUN/TURN URLs. Add a TURN server when people are not on
    // the same office network; STUN alone cannot cross every firewall.
    'call_ice_servers' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('SMACKCHAT_CALL_ICE_SERVERS', 'stun:stun.l.google.com:19302')),
    ))),

    // Optional TURN relay for people behind strict NAT/firewalls. Leave blank
    // to use STUN only. A TURN server needs long-term credentials. The URL list
    // is comma-separated so one credential can cover UDP, TCP, and TLS.
    'call_turn_urls' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('SMACKCHAT_CALL_TURN_URL', '')),
    ))),
    'call_turn_username' => env('SMACKCHAT_CALL_TURN_USERNAME'),
    'call_turn_credential' => env('SMACKCHAT_CALL_TURN_CREDENTIAL'),

    // Hosted TURN from Cloudflare Realtime, for servers that cannot run coturn
    // (shared hosting). Short-lived credentials are fetched and cached; see
    // App\Services\CloudflareTurn.
    'call_cloudflare_turn_key_id' => env('SMACKCHAT_CALL_CLOUDFLARE_TURN_KEY_ID'),
    'call_cloudflare_turn_token' => env('SMACKCHAT_CALL_CLOUDFLARE_TURN_TOKEN'),

    // The company's AI assistant. An owner or admin turns it on with the company's own API key.
    // Only the models listed here can be chosen, and the addresses are never taken from a request:
    // this server calls them. Change an address only to test against another server.
    'assistant' => [
        // What people see. The client has it in resources/js/lib/assistant.js; change both.
        'name' => 'Tock',
        // Messages one person can send in a day, until an owner or admin sets another number.
        'daily_messages' => 50,
        // A conversation nobody added to for this long is deleted.
        'retention_days' => 90,
        // A suggestion nobody confirmed by then is off: "clock me in" is not meant for tomorrow.
        'confirm_minutes' => 30,
        // One answer: how often the model may come back with requests, how many of them altogether, how
        // much it may suggest, how long it takes. The company pays for every round.
        'max_rounds' => 8,
        'max_calls' => 20,
        'max_actions' => 5,
        'max_seconds' => 150,
        'max_output_tokens' => 16000,
        // How much of the conversation the model gets to read again.
        'history_messages' => 30,
        'history_characters' => 60000,

        // `sees`: the model takes pictures, such as a letterhead to lay payslips out on.
        'providers' => [
            'claude' => [
                'name' => 'Claude',
                'company' => 'Anthropic',
                'url' => env('SMACKCHAT_ASSISTANT_CLAUDE_URL') ?: 'https://api.anthropic.com',
                'key_url' => 'https://platform.claude.com/settings/keys',
                'models' => [
                    'claude-haiku-5-5' => ['name' => 'Haiku 5.5', 'note' => 'Quick answers at the lowest cost', 'sees' => true],
                    'claude-opus-5-6' => ['name' => 'Opus 5.6', 'note' => 'Best at harder questions. Costs more', 'fallbacks' => true, 'sees' => true],
                ],
            ],
            'openai' => [
                'name' => 'ChatGPT',
                'company' => 'OpenAI',
                'url' => env('SMACKCHAT_ASSISTANT_OPENAI_URL') ?: 'https://api.openai.com/v1',
                'key_url' => 'https://platform.openai.com/api-keys',
                'models' => [
                    'gpt-6-luna' => ['name' => 'GPT-6 Luna', 'note' => 'Quick answers at the lowest cost', 'sees' => true],
                    'gpt-6.3-astra' => ['name' => 'GPT-6.3 Astra', 'note' => 'Best at harder questions. Costs more', 'sees' => true],
                ],
            ],
            'opencode' => [
                'name' => 'OpenCode',
                'company' => 'OpenCode',
                'url' => env('SMACKCHAT_ASSISTANT_OPENCODE_URL') ?: 'https://opencode.ai/inference/openai/v1',
                'key_url' => 'https://opencode.ai/console',
                'models' => [
                    'deepseek-v4.1-flash' => ['name' => 'DeepSeek V4.1 Flash', 'note' => 'Quick answers at a low cost'],
                ],
            ],
        ],
    ],
];
