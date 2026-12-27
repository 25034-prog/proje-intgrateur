<?php
session_start();
require_once '../config/database.php';
require_once '../config/convention_stage.php';
if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'etudiant') { header('Location: ../login.php'); exit; }
$db = getDB();
cs_installer($db);
$c = cs_get($db, (int)($_GET['id'] ?? 0));
if (!$c || (int)$c['etu_uid'] !== (int)$_SESSION['user_id'] || $c['statut'] === 'en_attente') { http_response_code(404); exit('Convention introuvable.'); }
echo cs_document_html($c, 'convention_stage.php', isset($_GET['pdf']));
