#!/bin/bash
set -eu
source_dir="$PWD"
d=$(mktemp -d)
cd "$d"
cp "$source_dir/telegram-bot-manager-nutgram.zip" v1.1.0-rc.11.zip
curl -fsSL --retry 2 https://github.com/Samatic69/telegram-bot-manager/releases/download/v1.1.0-rc.10/telegram-bot-manager-nutgram.zip -o v1.1.0-rc.10.zip
echo '58577a63ca8f970b2d90995d60c5b38618ba182a177df59ef5d6fd02fd22288c  v1.1.0-rc.10.zip' | sha256sum -c -
mkdir web
unzip -q v1.1.0-rc.10.zip -d web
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
ver=1.1.0-rc.11
php step.php "$ver" start
php step.php "$ver" next
grep -q '1.1.0-rc.10' web/bot/RELEASE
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
grep -q '1.1.0-rc.10' web/bot/RELEASE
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
grep -q '1.1.0-rc.11' web/bot/RELEASE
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


cat > check.php <<'PHP'
<?php
require 'app/ChatPanel.php';
$d=new Destinations(777);
function step($value,$click=false){
    global $d;
    static $i=100;
    $m=['chat'=>['id'=>777,'type'=>'private'],'message_id'=>$click?23:++$i];
    $row=$d->db->query("SELECT data FROM dialogs WHERE uid=777")->fetchColumn();
    $state=json_decode((string)$row,true);
    $event=$click?['callback_query'=>['id'=>'1','message'=>$m,'data'=>'dest:'.$state['kind'].':'.$value.':'.$state['nonce']]]:['message'=>$m+['text'=>$value]];
    if (!(new ChatPanel('local',777))->handle($event)) throw new Exception('unhandled');
    return json_decode((string)$d->db->query("SELECT data FROM dialogs WHERE uid=777")->fetchColumn(),true);
}
step('/newftp');step('https://ftp.example.com/');step('test');step('/start');step('sample');$s=step('fake-password');
if ($s['field']!=='review' || $s['folder']!=='/start' || $s['address']!=='ftp.example.com' || str_contains(json_encode($s),'fake-password')) throw new Exception('ftp');
step('confirm',true);
if ($d->active('ftp')) throw new Exception('unverified');
$actions=$d->offer(__FILE__,'before.txt');
$button=$actions[1]['callback_data'];
if (!str_starts_with($button,'dest:email:add:')) throw new Exception('missing add');
(new ChatPanel('local',777))->handle(['callback_query'=>['id'=>'2','message'=>['chat'=>['id'=>777,'type'=>'private'],'message_id'=>20],'data'=>$button]]);
step('test@example.com');step('mail');step('test',true);
if (!preg_match('/code is (\d{6})/',file_get_contents('mail.log'),$m)) throw new Exception('code');
step($m[1]);
if ($d->active('email')) throw new Exception('early activation');
step('confirm',true);
if (!$d->active('email') || !$d->offer(__FILE__,'test.txt')) throw new Exception('activation');
if (!str_contains(file_get_contents('out.log'),'dest:email:pick:'.substr($button,15))) throw new Exception('return to file');
function clickPanel($action){
    (new ChatPanel('local',777))->handle(['callback_query'=>['id'=>'4','message'=>['chat'=>['id'=>777,'type'=>'private'],'message_id'=>30],'data'=>'dest:'.$action]]);
}
clickPanel('files:0');
clickPanel('email:pick:'.substr($button,15));
$ticket=$d->db->query('SELECT code FROM dispatch LIMIT 1')->fetchColumn();
clickPanel('email:send:'.$ticket);
if (!ChatPanel::pump('local') || $d->db->query('SELECT state FROM outbox')->fetchColumn()!=='done') throw new Exception('queue');
clickPanel('history:0');
$d->db->exec("UPDATE outbox SET kind='ftp',state='queued'");
if (FileLifecycle::remove(__FILE__)) throw new Exception('queued file removed');
clickPanel('pause:'.$ticket);
if (FileLifecycle::remove(__FILE__)) throw new Exception('paused file removed');
if (ChatPanel::pump('local')) throw new Exception('pause');
clickPanel('go:'.$ticket);
if ($d->db->query('SELECT state FROM outbox')->fetchColumn()!=='queued') throw new Exception('resume');
clickPanel('stop:'.$ticket);
$d->db->exec("UPDATE outbox SET state='running',kind='email'");
ChatPanel::pump('local');
if ($d->db->query('SELECT state FROM outbox')->fetchColumn()!=='unknown') throw new Exception('ambiguous email replay');
if (!str_contains(file_get_contents('mail.log'),'Content-Disposition: attachment')) throw new Exception('attachment');
PHP
echo -e '#!/bin/sh\ncat > mail.log' > sink
chmod +x sink
php -d sendmail_path="$PWD/sink" check.php

mkdir remote
openssl req -x509 -newkey rsa:2048 -nodes -keyout key.pem -out cert.pem -days 1 -subj '/CN=localhost' -addext 'subjectAltName=DNS:localhost'
cat > fixture.py <<'PY'
from pyftpdlib.handlers import TLS_FTPHandler
from pyftpdlib.servers import FTPServer
from pyftpdlib.authorizers import DummyAuthorizer
a=DummyAuthorizer()
a.add_user('sample','test','remote',perm='elradfmwMT')
h=TLS_FTPHandler
h.authorizer=a
h.certfile='cert.pem'
h.keyfile='key.pem'
h.tls_control_required=h.tls_data_required=True
FTPServer(('127.0.0.1',21212),h).serve_forever()
PY
python fixture.py >ftp.log 2>&1 &
ftp_pid=$!
sleep 1
sed 's/FILTER_FLAG_IPV4|FILTER_FLAG_GLOBAL_RANGE/FILTER_FLAG_IPV4/' app/Outbound.php > local-test.php
cat > resume.php <<'PHP'
<?php
require 'local-test.php';
$p=['address'=>'localhost','port'=>21212,'folder'=>'/','login'=>'sample','password'=>'test'];
$fp=fopen('sample.bin','wb');
for ($i=0;$i<500;$i++) fwrite($fp,random_bytes(1048576));
fclose($fp);
file_put_contents('remote/upload-fixture.part',file_get_contents('sample.bin',false,null,0,1048576));
$steps=0;
do {
    if (++$steps>34) throw new Exception('resume stalled');
    $done=Outbound::upload($p,'sample.bin','finished.bin',null,'fixture',true);
} while (!$done);
if ($steps!==32) throw new Exception('unexpected chunk count');
echo "500 MiB complete in $steps passes\n";
PHP
php -d curl.cainfo="$PWD/cert.pem" resume.php || { cat ftp.log; exit 1; }
cmp sample.bin remote/finished.bin
kill "$ftp_pid"
