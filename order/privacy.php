<?php
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/constants.php';

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, private');

$cssVersion = @filemtime(__DIR__ . '/../assets/css/customer-menu.css') ?: '1';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#2f1d13">
    <meta name="robots" content="noindex, nofollow">
    <title><?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?> | Privacy Policy</title>
<?php require __DIR__ . '/../includes/favicon.php'; ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/customer-menu.css?v=<?= $cssVersion ?>">
    <style>
    body{margin:0;background:radial-gradient(circle at 12% 8%,rgba(255,255,255,.6),transparent 26%),
        radial-gradient(circle at 92% 16%,rgba(169,107,67,.1),transparent 24%),#f6efe5;
        color:#5d493a;font-family:"Plus Jakarta Sans",sans-serif;-webkit-font-smoothing:antialiased;
        min-height:100vh;display:flex;align-items:flex-start;justify-content:center;padding:28px 16px}
    .privacy-page{width:100%;max-width:640px}
    .privacy-brand{display:flex;align-items:center;gap:12px;margin-bottom:18px;text-decoration:none;color:inherit}
    .privacy-brand img{width:46px;height:46px;padding:3px;border-radius:50%;background:#fff;box-shadow:0 8px 18px -12px rgba(82,52,31,.6)}
    .privacy-brand strong{display:block;color:#2f2118;font-family:"Outfit",sans-serif;font-size:16px;font-weight:800}
    .privacy-brand small{color:#a08d7a;font-size:11.5px}
    .privacy-doc{background:#fffdf9;border:1px solid rgba(83,54,33,.12);border-radius:22px;padding:30px 26px;
        box-shadow:0 24px 60px -34px rgba(55,35,22,.42)}
    .privacy-doc h1{margin:0 0 4px;color:#2f2118;font-family:"Outfit",sans-serif;font-size:26px;font-weight:800;letter-spacing:-.02em}
    .privacy-doc .updated{margin:0 0 20px;color:#a08d7a;font-size:12px}
    .privacy-doc h2{margin:22px 0 8px;color:#6d432a;font-family:"Outfit",sans-serif;font-size:16px;font-weight:800}
    .privacy-doc p{margin:0 0 12px;color:#6f5b49;font-size:14px;line-height:1.7}
    .privacy-doc ul{margin:0 0 12px;padding-left:20px;color:#6f5b49;font-size:14px;line-height:1.7}
    .privacy-doc a{color:#6d432a;font-weight:700;text-underline-offset:3px}
    .privacy-back{display:inline-flex;align-items:center;margin-top:22px;padding:12px 22px;border:0;border-radius:999px;
        background:linear-gradient(135deg,#6d432a,#a96b43);color:#fff8ec;font-size:13.5px;font-weight:800;text-decoration:none}
    </style>
</head>
<body>
    <div class="privacy-page">
        <a class="privacy-brand" href="<?= BASE_URL ?>/order/">
            <img src="<?= BASE_URL ?>/assets/images/brew-bean-logo.svg" alt="">
            <span><strong><?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></strong><small><?= htmlspecialchars(APP_TAGLINE, ENT_QUOTES, 'UTF-8') ?></small></span>
        </a>
        <article class="privacy-doc">
            <h1>Privacy Policy</h1>
            <p class="updated">Last updated: <?= date('Y-m-d') ?></p>

            <p>To help maintain the security and proper operation of our online ordering system, we collect limited technical information, such as your device information, browser details, IP address, and session activity. This information is used for system functionality, security monitoring, and prevention of unauthorized access. Your information is handled responsibly in accordance with the Data Privacy Act of 2012.</p>

            <h2>Information we collect</h2>
            <ul>
                <li>Device and browser information transmitted when you open the digital menu.</li>
                <li>Your IP address, used to associate your menu session with your device.</li>
                <li>Session activity, including session creation time, expiration time, and the number of requests made during the session.</li>
            </ul>

            <h2>How we use the information</h2>
            <ul>
                <li>To operate the digital menu and keep your ordering session active.</li>
                <li>To monitor security and prevent unauthorized access to the ordering system.</li>
                <li>To maintain accurate session records for authorized administrators.</li>
            </ul>

            <h2>Data handling</h2>
            <p>Session tokens are never displayed to customers. IP addresses are masked by default and are visible only to authorized administrators. Session records expire automatically and may be removed after they are no longer needed.</p>

            <h2>Your rights</h2>
            <p>In accordance with the Data Privacy Act of 2012, you may request access to, correction of, or removal of your personal data by contacting the Brew &amp; Bean team.</p>

            <a class="privacy-back" href="<?= BASE_URL ?>/order/">Back to menu</a>
        </article>
    </div>
</body>
</html>