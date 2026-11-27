<?php
// Served to the router as hotspot/xentibill/login.html. $(...) are MikroTik template variables
// that the router fills in before showing the page to the guest.
?><!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="refresh" content="0; url=<?= e($portal) ?>?mac=$(mac-esc)&amp;ip=$(ip)&amp;link-login=$(link-login-only-esc)&amp;dst=$(link-orig-esc)">
<title>WiFi login</title>
</head>
<body style="font-family:sans-serif;text-align:center;padding-top:40px">
<p>Opening the WiFi login page…</p>
<p><a href="<?= e($portal) ?>?mac=$(mac-esc)&amp;ip=$(ip)&amp;link-login=$(link-login-only-esc)&amp;dst=$(link-orig-esc)">Tap here if nothing happens</a></p>
</body>
</html>
