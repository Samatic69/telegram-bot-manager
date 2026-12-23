#!/bin/bash
set -eu
source_dir="$PWD"
d=$(mktemp -d)
cd "$d"
cp "$source_dir/telegram-bot-manager-nutgram.zip" v1.1.0-rc.7.zip
curl -fsSL --retry 2 https://github.com/Samatic69/telegram-bot-manager/releases/download/v1.1.0-rc.6/telegram-bot-manager-nutgram.zip -o v1.1.0-rc.6.zip
echo 'd6337dc3c45b1356069bd625e5298d8cc0aaeaf416b3738744690ab0f90e9fb5  v1.1.0-rc.6.zip' | sha256sum -c -
mkdir web
unzip -q v1.1.0-rc.6.zip -d web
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
if ($argv[2]==='batch') {
 $src=file_get_contents($root.'/Settings/UpdatePanel.php');
 $start=strpos($src,'function advanceUpgrade');
 if ($start===false) throw new Exception('Missing new panel');
 file_put_contents(__DIR__.'/helper.php',"<?php\n".substr($src,$start,strpos($src,'function runtimeReport')-$start));
 require __DIR__.'/helper.php';
 advanceUpgrade($up,new GitHubRelease,'next');
} else $up->action($argv[2],['id'=>1,'asset_digest'=>'fixture'],new GitHubRelease);
echo $up->state()['phase'];
PHP
ver=1.1.0-rc.7
php step.php "$ver" start
php step.php "$ver" next
grep -q '1.1.0-rc.6' web/bot/RELEASE
test -f web/bot/tmp/upgrade-active
echo "interrupt: previous release still visible"
mv .tbm-upgrade-*/package.zip interrupted.zip
phase=$(php step.php "$ver" batch)
for i in {1..100}; do
  if [ "$phase" = restored ]; then break; fi
  phase=$(php step.php "$ver" next)
done
test "$phase" = restored
test ! -f web/bot/tmp/upgrade-active
grep -q '1.1.0-rc.6' web/bot/RELEASE
echo rollback-ok
php step.php "$ver" start
php step.php "$ver" next
for i in {1..100}; do
 phase=$(php step.php "$ver" batch)
 if [ "$phase" = done ]; then break; fi
done
test "$phase" = done
test ! -f web/bot/tmp/upgrade-active
grep -q local_secret web/bot/Settings/config.php
grep -q 777 web/bot/Settings/UserManager.php
grep -q '1.1.0-rc.7' web/bot/RELEASE
echo upgrade-complete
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

