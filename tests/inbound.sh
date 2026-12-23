#!/bin/bash
set -eu
d=$(mktemp -d)
cp -R bot "$d/bot"
cd "$d/bot"
mkdir -p tmp
echo '<?php return ["telegram"=>["API_KEY"=>"12345:local","webhook_secret"=>"local_secret"],"tmp"=>["web_base"=>"https://example.test/tmp"]];' > Settings/config.php
echo '<?php return ["users"=>[["id"=>777,"role"=>"owner","status"=>"active","username"=>"sample"]]];' > Settings/UserManager.php
sed -i 's@https://api.telegram.org@http://127.0.0.1:19876@g' modules/Messaging/Telegram/MessageHandler.php app/ChatPanel.php
echo '<?php file_put_contents("out.log",json_encode($_POST).PHP_EOL,FILE_APPEND); echo json_encode(["ok"=>true,"result"=>["message_id"=>23]]);' > mock.php
php -S 127.0.0.1:19876 mock.php >mock.log 2>&1 &
mock=$!
php -S 127.0.0.1:19877 >server.log 2>&1 &
server=$!
trap 'kill "$server" "$mock"; cat server.log; cat tmp/inbound-status.json || true; cat out.log || true' EXIT
sleep 1
post() {
curl -fsS -H 'Content-Type: application/json' -H 'X-Telegram-Bot-Api-Secret-Token: local_secret' --data "{\"update_id\":99,\"message\":{\"message_id\":17,\"date\":1700000000,\"chat\":{\"id\":777,\"type\":\"private\"},\"from\":{\"id\":777,\"is_bot\":false,\"first_name\":\"Sample\"},$1}}" http://127.0.0.1:19877/bot.php
}
post '"text":"/start"' | grep sendMessage
post '"text":"/panel"'
post '"document":{"file_name":"test.pdf","file_size":1024,"file_id":"abc","file_unique_id":"xyz","mime_type":"application/pdf"}'
grep -q 'accept:' out.log
grep -q pending_confirm tmp/queue/pending_jobs.json
echo inbound-confirmation-ok

touch tmp/upgrade-active
code=$(curl -s -o /dev/null -w '%{http_code}' -H 'X-Telegram-Bot-Api-Secret-Token: local_secret' -d '{}' http://127.0.0.1:19877/bot.php)
echo "upgrade marker status=$code"
test "$code" = 503
rm tmp/upgrade-active
code=$(curl -s -o /dev/null -w '%{http_code}' -d '{}' http://127.0.0.1:19877/bot.php)
echo "missing header status=$code"
test "$code" = 403
touch tmp/setup-pending.php
post '"text":"/start"'
grep -q setup_pending tmp/inbound-status.json
echo setup-pending-no-reply
