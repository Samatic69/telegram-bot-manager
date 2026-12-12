<?php
declare(strict_types=1);
$path=__DIR__.'/../bot/tmp/queue/dispatch.sqlite';
if (file_exists($path)) throw new RuntimeException('Use a clean checkout.');
require __DIR__.'/../bot/app/WorkQueue.php';
final class CallbackHandler {
    public bool $fail=true;
    public array $seen=[];
    public function showFailed(array $item,string $reason):void {}
    public function showRetryScheduled(array $item,int $retrySeconds):void {}
    public function deliverItem(string $id,array $item,callable $save): string {
        $this->seen[]=$id;
        if ($id==='b' && $this->fail) throw new DomainException('temporary delivery failure');
        if ($id==='temporary' && $this->fail) throw new UnexpectedValueException('temporary transport failure');
        return 'delivered';
    }
}
function check(bool $ok):void { if (!$ok) throw new RuntimeException('Queue regression'); }
$q=new WorkQueue();
$items=['a'=>['name'=>'first'],'b'=>['name'=>'second']];
$q->addItems($items); $q->addItems($items);
check((int)$q->counts()['waiting']===2);
$db=new PDO('sqlite:'.$path);
$db->exec("UPDATE items SET state='running',changed=0 WHERE id='a'");
$handler=new CallbackHandler();
check($q->runOne($handler) && $q->runOne($handler));
$counts=$q->counts();
check((int)$counts['delivered']===1 && (int)$counts['failed']===1 && !$q->runOne($handler));
$q->addItems(['c'=>['name'=>'third']]);
$db->exec("UPDATE items SET state='running',changed=".time()." WHERE id='c'");
// Holding the OS lock proves no worker is active; a persisted running row is an orphan.
check($q->runOne($handler));
$q->addItems(['d'=>['name'=>'fourth']]);
$db->exec("UPDATE items SET state='running',changed=0,attempts=3 WHERE id='d'");
check($q->runOne($handler) && (int)$q->counts()['failed']===2);
$q->retry('b'); $handler->fail=false;
check($q->runOne($handler) && (int)$q->counts()['delivered']===3 && !$q->runOne($handler));
check(count(array_filter($handler->seen,static fn($id)=>$id==='a'))===1);

$bulk=[];
for($i=0;$i<501;$i++) $bulk['bulk-'.$i]=['name'=>'bulk'];
try { $q->addItems($bulk); throw new RuntimeException('Queue capacity was not enforced'); }
catch (DomainException $e) { check(str_contains($e->getMessage(),'صف پردازش پر است')); }
check((int)($q->counts()['waiting']??0)===0);

$q->addItems(['temporary'=>['name'=>'retry'], 'next'=>['name'=>'next']]);
$handler->fail=true;
check($q->runOne($handler) && (int)$q->counts()['retry_wait']===1);
$handler->fail=false;
check($q->runOne($handler) && !$q->runOne($handler));
$db->exec("UPDATE items SET changed=0 WHERE id='temporary'");
check($q->runOne($handler) && !$q->runOne($handler));
check(array_slice($handler->seen,-3)===['temporary','next','temporary']);
