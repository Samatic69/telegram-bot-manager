<?php
return array (
  'otp' => 
  array (
    'length' => 6,
    'ttl_otp' => 60,
    'resend_cooldown' => 60,
    'max_attempts' => 3,
  ),
  'log' => 
  array (
    'log_file' => 'yes',
    'log_file_name' => 'system.json',
    'extra_security' => 'no',
    'log_debug' => 'yes',
    'size_file_tl' => 20,
    'size_file_pr' => 200,
    'ttl_forwarding' => 60,
    'log_type' => 'advanced',
    'timezone' => 'Asia/Tehran',
  ),
  'telegram' => 
  array (
    'API_KEY' => '8135636808:AAH9fKU7F7qfbBE3nJZ66x2G8Pd0NkL-Jus',
  ),
  'folders' => 
  array (
    'tmp' => true,
  ),
);
