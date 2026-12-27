<?php
require_once __DIR__ . '/_layout.php';
$db = part_guard();
require_once __DIR__ . '/../config/signature_perso.php';
$uid = (int)$_SESSION['user_id'];
[$message, $error] = sp_traiter($uid, 'partenariat');
part_head('Signature et tampon', 'signature.php');
?>
<?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
<?= sp_html($uid, 'partenariat') ?>
<?php part_foot(); ?>
