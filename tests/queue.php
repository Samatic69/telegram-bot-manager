<?php
declare(strict_types=1);
// CI runs against the clean release tree. Refuse to touch an existing queue.
$path=__DIR__.'/../bot/tmp/queue/dispatch.sqlite';
if (file_exists($path)) throw new RuntimeException('Use a clean checkout.');
require __DIR__.'/../bot/app/WorkQueue.php';
final class CallbackHandler {
    public bool $fail=true;
    public function deliverItem(string $id,array $item,callable $save): string {
        if ($id==='b' && $this->fail) throw new DomainException('temporary delivery failure');
        return 'delivered';
    }
}
function check(bool $ok):void { if (!$ok) throw new RuntimeException('Queue regression'); }
$q=new WorkQueue();
$items=['a'=>['name'=>'first'],'b'=>['name'=>'second']];
$q->addItems($items);
$q->addItems($items);
check((int)$q->counts()['waiting']===2);
$db=new PDO('sqlite:'.$path);
$db->exec("UPDATE items SET state='running',changed=0 WHERE id='a'");
$handler=new CallbackHandler();
check($q->runOne($handler) && $q->runOne($handler));
$counts=$q->counts();
check((int)$counts['delivered']===1 && (int)$counts['failed']===1 && !$q->runOne($handler));
$q->retry('b');
$handler->fail=false;
check($q->runOne($handler) && (int)$q->counts()['delivered']===2 && !$q->runOne($handler));
