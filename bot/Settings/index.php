<?php
// شروع سشن برای مدیریت احراز هویت
session_start();

// غیرفعال کردن کامل نمایش خطاها و لاگ‌گیری
error_reporting(0);
ini_set('display_errors', 0);
ini_set('log_errors', 0);

// بررسی احراز هویت کاربر
if (!isset($_SESSION['is_authenticated']) || $_SESSION['is_authenticated'] !== true) {
    header('Location: login.php');
    exit;
}

// تعریف ثابت نام برنامه
define('APP_NAME', 'سیستم مدیریت');
?>

<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>خوش آمدید - <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></title>
    <!-- Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <!-- FontAwesome برای آیکون‌ها -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" integrity="sha512-DTOQO9RWCH3ppGqcWaEA1BIZOC6xxalwEsw9c2QQeAIftl+Vegovlnee1c9QX4TctnWMn13TZye+giMm8e2LwA==" crossorigin="anonymous">
    <!-- فونت Vazirmatn -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/vazirmatn@33.0.0/dist/Vazirmatn-font-face.css">
    <style>
        /* استایل کلی صفحه */
        body {
            background: linear-gradient(135deg, #e0e7ff, #c3dafe);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: 'Vazirmatn', -apple-system, BlinkMacSystemFont, sans-serif;
        }

        /* استایل کانتینر اصلی */
        .container {
            max-width: 400px;
            background: #ffffff;
            border-radius: 15px;
            padding: 2rem;
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.15);
            text-align: center;
        }

        /* استایل عنوان */
        h1 {
            color: #2563eb;
            margin-bottom: 1rem;
            font-size: 1.8rem;
            font-weight: 600;
        }

        /* استایل پیام موفقیت */
        .alert-success {
            border-radius: 8px;
            font-size: 0.9rem;
            padding: 10px;
            margin-bottom: 1rem;
        }
    </style>
  <link rel="stylesheet" href="ui.css?v=1.0.5">
</head>
<body>
    <div class="container">
        <h1>
            <i class="fas fa-user-circle me-2"></i>
            خوش آمدید، <?= htmlspecialchars($_SESSION['username'], ENT_QUOTES, 'UTF-8') ?>!
        </h1>
        <div class="alert alert-success">
            در حال انتقال به داشبورد...
        </div>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>
    <script>
        // انتقال خودکار به داشبورد پس از 2 ثانیه
        setTimeout(() => {
            window.location.href = 'Dashboard.php';
        }, 2000);
    </script>
</body>
</html>