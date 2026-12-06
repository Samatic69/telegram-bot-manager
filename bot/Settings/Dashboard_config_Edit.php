<?php
// Dashboard_config_Edit.php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['is_authenticated']) || $_SESSION['is_authenticated'] !== true) {
    header('Location: login.php');
    exit;
}

$buttons = [];
$message = "";

// بررسی وجود فایل کانفیگ و ایجاد آن در صورت عدم وجود
if (!file_exists('Dashboard_config.php')) {
    $content = "<?php\n\n// دکمه‌ها\n\$buttons = [];\n";
    file_put_contents('Dashboard_config.php', $content);
}

// بارگذاری دکمه‌ها
include 'Dashboard_config.php';

// مرتب‌سازی دکمه‌ها بر اساس مقدار order
usort($buttons, function ($a, $b) {
    return $a['order'] <=> $b['order'];
});

// پیدا کردن اولین عدد موجود برای ترتیب
function getNextOrder($buttons) {
    $orders = array_column($buttons, 'order');
    sort($orders);
    $nextOrder = 1;
    foreach ($orders as $order) {
        if ($order > $nextOrder) {
            break;
        }
        $nextOrder = $order + 1;
    }
    return $nextOrder;
}

// اضافه کردن دکمه جدید
if (isset($_POST['add_button'])) {
    $buttons[] = ['label' => '', 'link' => '', 'order' => getNextOrder($buttons), 'emoji' => ''];
    // ذخیره دکمه‌های جدید در فایل
    $content = "<?php\n\n// دکمه‌ها\n\$buttons = " . var_export($buttons, true) . ";\n";
    file_put_contents('Dashboard_config.php', $content);
}

// حذف دکمه
if (isset($_POST['delete_button'])) {
    $indexToDelete = intval($_POST['delete_button']);
    if (isset($buttons[$indexToDelete])) {
        unset($buttons[$indexToDelete]);
        $buttons = array_values($buttons);
        // ذخیره تغییرات پس از حذف
        $content = "<?php\n\n// دکمه‌ها\n\$buttons = " . var_export($buttons, true) . ";\n";
        file_put_contents('Dashboard_config.php', $content);
    }
}

// پردازش فرم برای ویرایش دکمه‌ها
if ($_SERVER['REQUEST_METHOD'] == 'POST' && !isset($_POST['add_button']) && !isset($_POST['delete_button']) && !isset($_POST['exit'])) {
    $buttons = [];
    foreach ($_POST['label'] as $index => $label) {
        $link = $_POST['link'][$index] ?? '';
        $order = isset($_POST['order'][$index]) ? intval($_POST['order'][$index]) : 0;
        $emoji = $_POST['emoji'][$index] ?? '';
        $buttons[] = ['label' => $label, 'link' => $link, 'order' => $order, 'emoji' => $emoji];
    }

    // ذخیره دکمه‌ها به فایل Dashboard_config.php
    $content = "<?php\n\n// دکمه‌ها\n\$buttons = " . var_export($buttons, true) . ";\n";
    file_put_contents('Dashboard_config.php', $content);

    $message = "✅ ویرایش‌ها با موفقیت ذخیره شد!";
}

// پردازش دکمه خروج
if (isset($_POST['exit'])) {
    header("Location: Dashboard.php");
    exit();
}

// لیست ایموجی‌ها
$emojis = [
    '🔧', '👤', '⚙️', '📈', '📊', '🔔', '📝', '🔍', '💾', '🚀',
    '😊', '👍', '❤️', '⭐', '🔥', '🎉', '🏠', '📚', '🛠️', '📅',
    '💡', '🔒', '📩', '🌐', '⚡', '🗂️', '📋', '🎯', '🔄', '🖥️',
    '🗑️', '➕', '💻', '📱', '⚠️', '✅', '🚪', '👥', '📢', '🛡️'
];
?>

<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>✏️ ویرایش دکمه‌ها</title>
    <link href="https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/gh/rastikerdar/vazir-font@v30.1.0/dist/font-face.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <style>
        body {
            background: #f3f4f6;
            min-height: 100vh;
            font-family: 'Vazir', sans-serif;
            display: flex;
            justify-content: center;
            align-items: center;
        }
        .form-container {
            background: rgba(255, 255, 255, 0.1);
            padding: 2rem;
            border-radius: 1rem;
            box-shadow: 0 8px 16px rgba(0, 0, 0, 0.15);
            backdrop-filter: blur(10px);
            width: 90%;
            max-width: 600px;
            margin: 2rem;
        }
        .header {
            background: #0d6dfd;
            color: white;
            padding: 1.5rem;
            border-radius: 0.75rem;
            text-align: center;
            margin-bottom: 2rem;
        }
        .button-container {
            display: flex;
            flex-direction: column;
            gap: 1.5rem;
            margin-bottom: 1.5rem;
        }
        .input-group {
            background: white;
            padding: 1rem;
            border-radius: 0.75rem;
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.1);
        }
        input[type='text'], input[type='number'] {
            width: 100%;
            padding: 0.75rem;
            margin: 0.5rem 0;
            border: 1px solid #d1d5db;
            border-radius: 0.5rem;
            font-size: 1rem;
            color: #1f2937;
            transition: border-color 0.3s ease;
        }
        input:focus {
            outline: none;
            border-color: #0d6dfd;
            box-shadow: 0 0 5px rgba(13, 109, 253, 0.3);
        }
        label {
            font-weight: 500;
            color: #1f2937;
            margin-bottom: 0.25rem;
            display: block;
        }
        .emoji-container {
            position: relative;
        }
        .emoji-input {
            cursor: pointer;
        }
        .emoji-picker {
            display: none;
            position: absolute;
            top: 100%;
            left: 0;
            right: 0;
            background: white;
            border: 1px solid #d1d5db;
            border-radius: 0.5rem;
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.1);
            height: 60px;
            overflow-x: auto;
            overflow-y: hidden;
            white-space: nowrap;
            z-index: 1000;
            padding: 0.5rem;
            scroll-behavior: smooth;
            -webkit-overflow-scrolling: touch;
        }
        .emoji-option {
            display: inline-block;
            padding: 0.5rem;
            text-align: center;
            cursor: pointer;
            border-radius: 0.25rem;
            transition: background 0.2s;
            font-size: 1.5rem;
            margin-right: 0.5rem;
        }
        .emoji-option:hover {
            background: #e5e7eb;
        }
        .action-button {
            padding: 0.75rem 1.5rem;
            color: white;
            border: none;
            border-radius: 0.5rem;
            font-size: 1rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.1);
            position: relative;
            overflow: hidden;
            margin: 0.5rem;
        }
        .action-button.save {
            background: #28a745;
        }
        .action-button.save:hover {
            background: #218838;
            transform: translateY(-2px);
            box-shadow: 0 6px 12px rgba(0, 0, 0, 0.15);
        }
        .action-button.refresh {
            background: #0d6efd;
        }
        .action-button.refresh:hover {
            background: #1e88e5;
            transform: translateY(-2px);
            box-shadow: 0 6px 12px rgba(0, 0, 0, 0.15);
        }
        .action-button.exit {
            background: #6c757d;
        }
        .action-button.exit:hover {
            background: #5c636a;
            transform: translateY(-2px);
            box-shadow: 0 6px 12px rgba(0, 0, 0, 0.15);
        }
        .action-button.add {
            background: #28a745;
        }
        .action-button.add:hover {
            background: #218838;
            transform: translateY(-2px);
            box-shadow: 0 6px 12px rgba(0, 0, 0, 0.15);
        }
        .action-button.delete {
            background: #f43f5e;
        }
        .action-button.delete:hover {
            background: #e11d48;
            transform: translateY(-2px);
            box-shadow: 0 6px 12px rgba(0, 0, 0, 0.15);
        }
        .action-button:active {
            transform: translateY(0);
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
        }
        .action-button::before {
            content: '';
            position: absolute;
            top: 0;
            left: -100%;
            width: 100%;
            height: 100%;
            background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.2), transparent);
            transition: 0.5s;
        }
        .action-button:hover::before {
            left: 100%;
        }
        .button-group {
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem;
            justify-content: flex-end;
            align-items: center;
        }
        .message-success {
            color: #10b981;
            font-size: 1.25rem;
            text-align: center;
            margin-top: 1.5rem;
            font-weight: 500;
        }
        @media (max-width: 640px) {
            .form-container {
                padding: 1.5rem;
            }
            .action-button {
                font-size: 0.9rem;
                padding: 0.6rem 1rem;
            }
            .emoji-option {
                font-size: 1.2rem;
                padding: 0.3rem;
                margin-right: 0.3rem;
            }
            .emoji-picker {
                height: 50px;
            }
        }
        @media (min-width: 641px) {
            .emoji-picker {
                width: 400px;
            }
        }
    </style>
  <link rel="stylesheet" href="ui.css?v=1.0.3">
</head>
<body>
    <div class="form-container">
        <div class="header">
            <h2 class="text-2xl md:text-3xl font-bold">✏️ ویرایش دکمه‌ها</h2>
        </div>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(bin2hex(random_bytes(32)), ENT_QUOTES, 'UTF-8'); ?>">
            <?php foreach ($buttons as $index => $button): ?>
                <div class="button-container">
                    <div class="input-group">
                        <label>نام دکمه:</label>
                        <input type="text" name="label[]" value="<?php echo htmlspecialchars($button['label'], ENT_QUOTES, 'UTF-8'); ?>">
                        <label>آدرس:</label>
                        <input type="text" name="link[]" value="<?php echo htmlspecialchars($button['link'], ENT_QUOTES, 'UTF-8'); ?>">
                        <label>ترتیب:</label>
                        <input type="number" name="order[]" value="<?php echo htmlspecialchars($button['order'], ENT_QUOTES, 'UTF-8'); ?>">
                        <label>ایموجي (اختیاری):</label>
                        <div class="emoji-container">
                            <input type="text" name="emoji[]" class="emoji-input" value="<?php echo htmlspecialchars($button['emoji'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" readonly onclick="togglePicker('picker-<?php echo $index; ?>')">
                            <div class="emoji-picker" id="picker-<?php echo $index; ?>">
                                <?php foreach ($emojis as $emoji): ?>
                                    <span class="emoji-option" onclick="selectEmoji('<?php echo $index; ?>', '<?php echo $emoji; ?>')"><?php echo $emoji; ?></span>
                                <?php endforeach; ?>
                                <span class="emoji-option" onclick="selectEmoji('<?php echo $index; ?>', '')">بدون ایموجی</span>
                            </div>
                        </div>
                        <button type="submit" name="delete_button" value="<?php echo $index; ?>" class="action-button delete">🗑️ حذف دکمه</button>
                    </div>
                </div>
            <?php endforeach; ?>
            <div class="button-group">
                <button type="submit" name="add_button" class="action-button add">➕ اضافه کردن دکمه جدید</button>
                <button type="submit" class="action-button save">
                    <i class="bi bi-save"></i> ذخیره
                </button>
                <button type="button" onclick="location.reload();" class="action-button refresh">
                    <i class="bi bi-arrow-repeat"></i> بروزرسانی
                </button>
                <button type="submit" name="exit" class="action-button exit">
                    <i class="bi bi-box-arrow-right"></i> بازگشت
                </button>
            </div>
        </form>
        <?php if (!empty($message)): ?>
            <p class="message-success"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></p>
        <?php endif; ?>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const elements = document.querySelectorAll('.input-group, .action-button, .message-success');
            elements.forEach((el, index) => {
                el.style.opacity = '0';
                el.style.transform = 'scale(0.9)';
                setTimeout(() => {
                    el.style.transition = 'opacity 0.6s ease, transform 0.6s ease';
                    el.style.opacity = '1';
                    el.style.transform = 'scale(1)';
                }, index * 100);
            });
        });

        function togglePicker(pickerId) {
            const picker = document.getElementById(pickerId);
            const isVisible = picker.style.display === 'flex';
            document.querySelectorAll('.emoji-picker').forEach(p => p.style.display = 'none');
            picker.style.display = isVisible ? 'none' : 'flex';
        }

        function selectEmoji(index, emoji) {
            const input = document.getElementsByName('emoji[]')[index];
            input.value = emoji;
            document.getElementById(`picker-${index}`).style.display = 'none';
        }

        document.addEventListener('click', (event) => {
            if (!event.target.closest('.emoji-container')) {
                document.querySelectorAll('.emoji-picker').forEach(picker => {
                    picker.style.display = 'none';
                });
            }
        });
    </script>
</body>
</html>