<?php
declare(strict_types=1);

function panelActions(string $page, bool $preview = false): void
{
    $queue = $page === 'queue';
    $cookie = $queue ? 'tbm_queue_refresh' : 'tbm_update_channel';
    $options = $queue ? ['30'=>'هر ۳۰ ثانیه','60'=>'هر دقیقه','0'=>'دستی'] : ['stable'=>'پایدار','preview'=>'آزمایشی'];
    $selected = $queue ? ($_COOKIE[$cookie] ?? '30') : ($preview ? 'preview' : 'stable');
    $refresh = $queue ? 'queue.php' : 'UpdatePanel.php?channel='.($preview ? 'preview' : 'stable');
?>
<section class="panel tm-preferences" aria-label="تنظیمات نمایش">
<h2 class="tm-section-title">تنظیمات نمایش</h2>
<label for="tm-choice"><?= $queue ? 'تازه‌سازی خودکار وضعیت صف' : 'کانال پیش‌فرض به‌روزرسانی' ?></label>
<select id="tm-choice"><?php foreach ($options as $key=>$label): ?><option value="<?= $key ?>" <?= (string)$key === $selected ? 'selected' : '' ?>><?= $label ?></option><?php endforeach ?></select>
</section>
<div class="tm-actions">
<button type="button" class="action-button save" id="tm-save">ذخیره</button>
<a class="action-button refresh" href="<?= $refresh ?>">بروزرسانی</a>
<a class="action-button exit" href="Dashboard.php">بازگشت</a>
</div><small role="status" id="tm-result"></small>
<?php $is_included = true; echo function_exists('generate_server_info') ? generate_server_info() : include __DIR__.'/Footer.php'; ?>
<script>
document.getElementById('tm-save').addEventListener('click', () => {
    const value = document.getElementById('tm-choice').value;
    const name = <?= json_encode($cookie) ?>;
    document.cookie = name+'='+value+'; Max-Age=31536000; SameSite=Lax; Secure';
    if (!document.cookie.split('; ').includes(name+'='+value)) {
        document.getElementById('tm-result').textContent = 'مرورگر اجازه ذخیره تنظیم را نداد.';
        return;
    }
    location.assign(<?= $queue ? "'queue.php?saved=1'" : "'UpdatePanel.php?saved=1&channel='+value" ?>);
});
</script>
<?php if (($_GET['saved'] ?? '') === '1'): ?><p role="status">تنظیم نمایش در این مرورگر ذخیره شد.</p><?php endif;
}
