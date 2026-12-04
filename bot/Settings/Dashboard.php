<?php
// Dashboard.php

session_start();
if (!isset($_SESSION['is_authenticated']) || $_SESSION['is_authenticated'] !== true) {
    header('Location: login.php');
    exit;
}

$buttons = [];
if (file_exists('Dashboard_config.php')) {
    include 'Dashboard_config.php';
}

usort($buttons, function ($a, $b) {
    return $a['order'] <=> $b['order'];
});

$message = empty($buttons) ? "⚠️ هیچ دکمه‌ای برای نمایش وجود ندارد." : "";
?>

<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>📊 داشبورد تنظیمات</title>
    <!-- Tailwind CSS CDN -->
    <link href="https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css" rel="stylesheet">
    <!-- فونت وزیر -->
    <link href="https://cdn.jsdelivr.net/gh/rastikerdar/vazir-font@v30.1.0/dist/font-face.css" rel="stylesheet">
    <style>
        body {
            background: #f3f4f6; /* خاکستری روشن */
            min-height: 100vh;
            font-family: 'Vazir', sans-serif;
            display: flex;
            justify-content: center;
            align-items: center;
        }
        .container {
            max-width: 1280px;
            margin: 2rem;
        }
        .button-container {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 1.5rem;
            padding: 1.5rem;
            background: rgba(255, 255, 255, 0.1);
            border-radius: 1rem;
            backdrop-filter: blur(10px);
        }
        .dashboard-button {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
            padding: 1.5rem;
            background: #0d6dfd; /* آبی روشن */
            color: white; /* متن سفید */
            border-radius: 0.75rem;
            text-align: center;
            font-size: 1.1rem;
            font-weight: 600;
            transition: all 0.3s ease;
            box-shadow: 0 8px 16px rgba(0, 0, 0, 0.15);
            position: relative;
            overflow: hidden;
        }
        .dashboard-button:hover {
            background: #1e88e5; /* آبی روشن‌تر برای هاور */
            transform: translateY(-4px);
            box-shadow: 0 12px 24px rgba(0, 0, 0, 0.2);
        }
        .dashboard-button:active {
            transform: translateY(0);
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.1);
        }
        .dashboard-button::before {
            content: '';
            position: absolute;
            top: 0;
            left: -100%;
            width: 100%;
            height: 100%;
            background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.2), transparent);
            transition: 0.5s;
        }
        .dashboard-button:hover::before {
            left: 100%;
        }
        .emoji {
            font-size: 1.5rem;
        }
        .message-error {
            color: #f43f5e; /* قرمز روشن */
            font-size: 1.5rem;
            text-align: center;
            margin: 2rem 0;
            font-weight: 500;
        }
        .header {
            background: #0d6dfd; /* آبی روشن */
            color: white; /* متن سفید */
            padding: 1.5rem;
            border-radius: 0.75rem;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1);
            margin-bottom: 2rem;
        }
        @media (max-width: 640px) {
            .button-container {
                grid-template-columns: 1fr;
            }
            .dashboard-button {
                font-size: 1rem;
                padding: 1.2rem;
            }
        }
    </style>
</head>
<body><p dir="rtl"><a href="queue.php">صف و ادامهٔ پردازش</a></p>
    <div class="container mx-auto px-4 py-8">
        <div class="header">
            <h1 class="text-2xl md:text-4xl font-bold text-center">📊 داشبورد تنظیمات</h1>
        </div>
        <div class="button-container">
            <?php if (!empty($buttons)): ?>
                <?php foreach ($buttons as $button): ?>
                    <button class="dashboard-button" onclick="window.location.href='<?php echo htmlspecialchars($button['link']); ?>'">
                        <?php if (!empty($button['emoji'])): ?>
                            <span class="emoji"><?php echo htmlspecialchars($button['emoji']); ?></span>
                        <?php endif; ?>
                        <span><?php echo htmlspecialchars($button['label']); ?></span>
                    </button>
                <?php endforeach; ?>
            <?php else: ?>
                <p class="message-error"><?php echo $message; ?></p>
            <?php endif; ?>
        </div>
    </div>

    <!-- JavaScript برای انیمیشن بارگذاری -->
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const buttons = document.querySelectorAll('.dashboard-button');
            buttons.forEach((button, index) => {
                button.style.opacity = '0';
                button.style.transform = 'scale(0.9)';
                setTimeout(() => {
                    button.style.transition = 'opacity 0.6s ease, transform 0.6s ease';
                    button.style.opacity = '1';
                    button.style.transform = 'scale(1)';
                }, index * 150);
            });
        });
    </script>
</body>
</html>