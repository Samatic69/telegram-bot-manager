<?php
declare(strict_types=1);

return [
    'telegram' => [
        'API_KEY' => 'REPLACE_WITH_NEW_BOT_TOKEN',
        // Optional Telegram webhook secret; use 1-256 chars from A-Z, a-z, 0-9, _ or -.
        'webhook_secret' => '',
    ],
    'mtproto' => [
        // Generate a new random secret and use it only between this bot and its worker.
        'relay_secret' => '',
        // Username of this bot, for example @YourBotName; required for MTProto file retrieval.
        'bot_peer' => '',
        // Optional explicit public URL to app/mtrelay.php. Leave blank for auto-detection.
        'relay_url' => '',
    ],
    'tmp' => [
        // Public URL of this installation's /tmp folder; leave blank to auto-detect.
        'web_base' => '',
    ],
    'otp' => [
        'length' => 6,
        'ttl_otp' => 120,
        'resend_cooldown' => 60,
        'max_attempts' => 3,
    ],
    'log' => [
        'log_file' => 'yes',
        'log_file_name' => 'system.json',
        'extra_security' => 'yes',
        'log_debug' => 'no',
        'size_file_tl' => 20,
        'size_file_pr' => 200,
        'ttl_forwarding' => 3600,
        'log_type' => 'advanced',
        'timezone' => 'Asia/Tehran',
    ],
];
