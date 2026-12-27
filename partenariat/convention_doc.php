<?php
session_start();
require_once '../config/database.php';
require_once '../config/convention.php';
if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'partenariat') { header('Location: ../login.php'); exit; }
$db = getDB();
conv_installer($db);
$c = conv_get($db, (int)($_GET['id'] ?? 0));
if (!$c || (int)$c['org_uid'] !== (int)$_SESSION['user_id']) { http_response_code(404); exit('Convention introuvable.'); }
echo conv_document_html($c, 'conventions.php', isset($_GET['pdf']));
