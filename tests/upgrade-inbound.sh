#!/bin/bash
set -eu
source_dir="$PWD"
d=$(mktemp -d)
cd "$d"
curl -fsSL --retry 2 https://github.com/Samatic69/telegram-bot-manager/releases/download/v1.0.9/telegram-bot-manager-nutgram.zip -o v1.0.9.zip
echo '08186b40f02a50221ea4b7b3ede1d4194aa5e05a4d9c7538f46dafdaf5ab0ff1  v1.0.9.zip' | sha256sum -c -
curl -fsSL --retry 2 https://github.com/Samatic69/telegram-bot-manager/releases/download/v1.1.0-rc.2/telegram-bot-manager-nutgram.zip -o v1.1.0-rc.2.zip
echo '11fa34a6d1d024e628a931d61b5e680c35ec9a78f4244100a62b2a8f633232f1  v1.1.0-rc.2.zip' | sha256sum -c -
curl -fsSL --retry 2 https://github.com/Samatic69/telegram-bot-manager/releases/download/v1.1.0-rc.4/telegram-bot-manager-nutgram.zip -o v1.1.0-rc.4.zip
echo '21d56812c0f0bf3a7da49b358a0e992c8c2e5c7a62545b0b88fb1b790254c06f  v1.1.0-rc.4.zip' | sha256sum -c -
curl -fsSL --retry 2 https://github.com/Samatic69/telegram-bot-manager/releases/download/v1.1.0-rc.5/telegram-bot-manager-nutgram.zip -o v1.1.0-rc.5.zip
echo '68a18f8186321b75d870aa6d973559fc781d6f2dde6be7ea6bd8d53c652c8083  v1.1.0-rc.5.zip' | sha256sum -c -
curl -fsSL --retry 2 https://github.com/Samatic69/telegram-bot-manager/releases/download/v1.1.0-rc.6/telegram-bot-manager-nutgram.zip -o v1.1.0-rc.6.zip
echo 'd6337dc3c45b1356069bd625e5298d8cc0aaeaf416b3738744690ab0f90e9fb5  v1.1.0-rc.6.zip' | sha256sum -c -
unzip -Z1 v1.1.0-rc.6.zip | grep -v '/
unzip -q v1.0.9.zip -d web
cd web/bot

mkdir -p tmp
echo '<?php return ["telegram"=>["API_KEY"=>"12345:local","webhook_secret"=>"local_secret"],"tmp"=>["web_base"=>"https://example.test/tmp"]];' > Settings/config.php
echo '<?php return ["users"=>[["id"=>777,"role"=>"owner","status"=>"active","username"=>"sample"]]];' > Settings/UserManager.php

php -r 'require "app/WorkQueue.php"; new WorkQueue();'
cd ../..
cat > step.php <<'PHP'
<?php
$_SERVER['DOCUMENT_ROOT']=__DIR__.'/web';
$root=__DIR__.'/web/bot';
require $root.'/app/Upgrade.php';
class GitHubRelease {
 function downloadPackage(int $id,string $dst):array {
 global $argv;
 copy('v'.$argv[1].'.zip',$dst);
 return ['version'=>$argv[1],'asset_digest'=>'fixture','published_at'=>'2026-12-20'];
 }
}
$up=new Upgrade($root);
$up->action($argv[2],['id'=>1,'asset_digest'=>'fixture'],new GitHubRelease);
echo $up->state()['phase'];
PHP
for ver in 1.1.0-rc.2 1.1.0-rc.4 1.1.0-rc.5 1.1.0-rc.6; do
  php step.php "$ver" start
  for i in {1..120}; do
    phase=$(php step.php "$ver" continue)
    if [ "$phase" = done ]; then break; fi
    if [ "$ver" = 1.1.0-rc.6 ] && grep -q "$ver" web/bot/RELEASE && [ ! -f probed ]; then
        echo "TARGET_VISIBLE_BUT_INCOMPLETE step=$i"
        touch probed
        php -S 127.0.0.1:19889 -t web/bot >probe.log 2>&1 &
        pid=$!
        sleep 1
        curl -sS -o /dev/null -w 'interrupted status=%{http_code}\n' -H 'X-Telegram-Bot-Api-Secret-Token: local_secret' -d '{"message":{"text":"/start","chat":{"id":777,"type":"private"},"from":{"id":777}}}' http://127.0.0.1:19889/bot.php
        kill "$pid"
    fi
  done
  echo " upgrade=$ver phase=$phase steps=$i"
  test "$phase" = done
  test ! -f web/bot/tmp/upgrade-active
  grep -q local_secret web/bot/Settings/config.php
  grep -q 777 web/bot/Settings/UserManager.php
done
cd web/bot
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

 | cat -n | grep -E 'bot/(RELEASE|bot.php|app/ChatPanel.php)
unzip -q v1.0.9.zip -d web
cd web/bot

mkdir -p tmp
echo '<?php return ["telegram"=>["API_KEY"=>"12345:local","webhook_secret"=>"local_secret"],"tmp"=>["web_base"=>"https://example.test/tmp"]];' > Settings/config.php
echo '<?php return ["users"=>[["id"=>777,"role"=>"owner","status"=>"active","username"=>"sample"]]];' > Settings/UserManager.php

php -r 'require "app/WorkQueue.php"; new WorkQueue();'
cd ../..
cat > step.php <<'PHP'
<?php
$_SERVER['DOCUMENT_ROOT']=__DIR__.'/web';
$root=__DIR__.'/web/bot';
require $root.'/app/Upgrade.php';
class GitHubRelease {
 function downloadPackage(int $id,string $dst):array {
 global $argv;
 copy('v'.$argv[1].'.zip',$dst);
 return ['version'=>$argv[1],'asset_digest'=>'fixture','published_at'=>'2026-12-20'];
 }
}
$up=new Upgrade($root);
$up->action($argv[2],['id'=>1,'asset_digest'=>'fixture'],new GitHubRelease);
echo $up->state()['phase'];
PHP
for ver in 1.1.0-rc.2 1.1.0-rc.4 1.1.0-rc.5 1.1.0-rc.6; do
  php step.php "$ver" start
  for i in {1..120}; do
    phase=$(php step.php "$ver" continue)
    if [ "$phase" = done ]; then break; fi
    if [ "$ver" = 1.1.0-rc.6 ] && grep -q "$ver" web/bot/RELEASE && [ ! -f probed ]; then
        echo "TARGET_VISIBLE_BUT_INCOMPLETE step=$i"
        touch probed
        php -S 127.0.0.1:19889 -t web/bot >probe.log 2>&1 &
        pid=$!
        sleep 1
        curl -sS -o /dev/null -w 'interrupted status=%{http_code}\n' -H 'X-Telegram-Bot-Api-Secret-Token: local_secret' -d '{"message":{"text":"/start","chat":{"id":777,"type":"private"},"from":{"id":777}}}' http://127.0.0.1:19889/bot.php
        kill "$pid"
    fi
  done
  echo " upgrade=$ver phase=$phase steps=$i"
  test "$phase" = done
  test ! -f web/bot/tmp/upgrade-active
  grep -q local_secret web/bot/Settings/config.php
  grep -q 777 web/bot/Settings/UserManager.php
done
cd web/bot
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


mkdir web
unzip -q v1.0.9.zip -d web
cd web/bot

mkdir -p tmp
echo '<?php return ["telegram"=>["API_KEY"=>"12345:local","webhook_secret"=>"local_secret"],"tmp"=>["web_base"=>"https://example.test/tmp"]];' > Settings/config.php
echo '<?php return ["users"=>[["id"=>777,"role"=>"owner","status"=>"active","username"=>"sample"]]];' > Settings/UserManager.php

php -r 'require "app/WorkQueue.php"; new WorkQueue();'
cd ../..
cat > step.php <<'PHP'
<?php
$_SERVER['DOCUMENT_ROOT']=__DIR__.'/web';
$root=__DIR__.'/web/bot';
require $root.'/app/Upgrade.php';
class GitHubRelease {
 function downloadPackage(int $id,string $dst):array {
 global $argv;
 copy('v'.$argv[1].'.zip',$dst);
 return ['version'=>$argv[1],'asset_digest'=>'fixture','published_at'=>'2026-12-20'];
 }
}
$up=new Upgrade($root);
$up->action($argv[2],['id'=>1,'asset_digest'=>'fixture'],new GitHubRelease);
echo $up->state()['phase'];
PHP
for ver in 1.1.0-rc.2 1.1.0-rc.4 1.1.0-rc.5 1.1.0-rc.6; do
  php step.php "$ver" start
  for i in {1..120}; do
    phase=$(php step.php "$ver" continue)
    if [ "$phase" = done ]; then break; fi
    if [ "$ver" = 1.1.0-rc.6 ] && grep -q "$ver" web/bot/RELEASE && [ ! -f probed ]; then
        echo "TARGET_VISIBLE_BUT_INCOMPLETE step=$i"
        touch probed
        php -S 127.0.0.1:19889 -t web/bot >probe.log 2>&1 &
        pid=$!
        sleep 1
        curl -sS -o /dev/null -w 'interrupted status=%{http_code}\n' -H 'X-Telegram-Bot-Api-Secret-Token: local_secret' -d '{"message":{"text":"/start","chat":{"id":777,"type":"private"},"from":{"id":777}}}' http://127.0.0.1:19889/bot.php
        kill "$pid"
    fi
  done
  echo " upgrade=$ver phase=$phase steps=$i"
  test "$phase" = done
  test ! -f web/bot/tmp/upgrade-active
  grep -q local_secret web/bot/Settings/config.php
  grep -q 777 web/bot/Settings/UserManager.php
done
cd web/bot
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

