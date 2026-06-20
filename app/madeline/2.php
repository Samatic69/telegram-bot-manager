<?php

// PHP 8.2+ is required.

if (!file_exists('madeline.php')) {
    copy('https://phar.madelineproto.xyz/madeline.php', 'madeline.php');
}
include 'madeline.php';

$MadelineProto = new \danog\MadelineProto\API('session.madeline');
$MadelineProto->start();


try {
    $MadelineProto->messages->sendMessage([
        'peer' => '@sahmadmousavii',
        'message' => 'سلام',
    ]);
    $MadelineProto->echo('پیام با موفقیت ارسال شد.');
} catch (\danog\MadelineProto\RPCErrorException $e) {
    $MadelineProto->logger($e);
    $MadelineProto->echo('خطا در ارسال پیام: ' . $e->getMessage());
}

