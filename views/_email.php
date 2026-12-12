<?php

declare(strict_types=1);

/*
 * Layout of HTML emails (D26), rendered by mail_send() with view_render(): it sees only $subject and $content.
 * Mail clients ignore stylesheets and classes, so the styles are inline and minimal; no Tailwind here.
 * A button in an email view: <a href="…" style="display:inline-block;padding:12px 20px;border-radius:8px;
 * background:#2563eb;color:#ffffff;text-decoration:none;font-weight:600">…</a>
 */
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($subject) ?></title>
</head>

<body style="margin:0;padding:24px;background:#f9fafb;color:#374151;font-family:system-ui,-apple-system,'Segoe UI',Roboto,sans-serif;font-size:16px;line-height:1.5">
    <div style="max-width:560px;margin:0 auto;padding:32px;background:#ffffff;border:1px solid #e5e7eb;border-radius:12px">
        <?= $content ?>
    </div>
    <p style="max-width:560px;margin:16px auto 0;color:#6b7280;font-size:13px;text-align:center"><?= e(view_site_name()) ?></p>
</body>

</html>
