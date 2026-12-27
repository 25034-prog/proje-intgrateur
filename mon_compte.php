<?php
// ============================================================
// mon_compte.php — Mon compte (tous les rôles)
// - Changer son mot de passe (mot de passe actuel obligatoire)
// - Changer son e-mail de connexion (sauf étudiants : leur e-mail est lié au matricule)
// Le lien « Mon compte » est ajouté automatiquement dans le menu de chaque espace (assets/responsive.js).
// ============================================================
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/identite_etudiant.php';
if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }

$db = getDB();
$uid = (int)$_SESSION['user_id'];
$role = $_SESSION['user_role'] ?? '';
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

$espaces = ['administrateur' => 'admin', 'enseignant' => 'enseignant', 'etudiant' => 'etudiant', 'entreprise' => 'entreprise', 'partenariat' => 'partenariat', 'direction' => 'direction'];
$retour = ($espaces[$role] ?? 'etudiant') . '/dashboard.php';
$roles_lib = ['administrateur' => 'Administrateur', 'enseignant' => 'Enseignant', 'etudiant' => 'Étudiant', 'entreprise' => 'Entreprise', 'partenariat' => 'Organisation partenaire', 'direction' => 'Direction'];
$email_modifiable = $role !== 'etudiant';
const MDP_MIN = 8;

$st = $db->prepare("SELECT id, email, password, nom, prenom FROM utilisateurs WHERE id = ?");
$st->execute([$uid]);
$u = $st->fetch(PDO::FETCH_ASSOC);
if (!$u) { session_destroy(); header('Location: login.php'); exit; }

// Jeton anti-formulaire piégé
if (empty($_SESSION['compte_jeton'])) $_SESSION['compte_jeton'] = bin2hex(random_bytes(16));
$ok = ''; $err = ''; $onglet = 'mdp';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $onglet = $action === 'email' ? 'email' : 'mdp';
    if (!hash_equals($_SESSION['compte_jeton'], (string)($_POST['jeton'] ?? ''))) {
        $err = "La page a expiré. Rechargez-la et recommencez.";
    } elseif (!password_verify((string)($_POST['actuel'] ?? ''), $u['password'])) {
        $err = "Mot de passe actuel incorrect.";
    } elseif ($action === 'mdp') {
        $n1 = (string)($_POST['nouveau'] ?? '');
        $n2 = (string)($_POST['confirmation'] ?? '');
        if (mb_strlen($n1) < MDP_MIN) $err = "Le nouveau mot de passe doit contenir au moins " . MDP_MIN . " caractères.";
        elseif (!preg_match('/[A-Za-z]/', $n1) || !preg_match('/\d/', $n1)) $err = "Le nouveau mot de passe doit contenir au moins une lettre et un chiffre.";
        elseif ($n1 !== $n2) $err = "Les deux nouveaux mots de passe ne sont pas identiques.";
        elseif (password_verify($n1, $u['password'])) $err = "Le nouveau mot de passe doit être différent de l'actuel.";
        else {
            $db->prepare("UPDATE utilisateurs SET password = ? WHERE id = ?")->execute([password_hash($n1, PASSWORD_DEFAULT), $uid]);
            session_regenerate_id(true);
            $ok = "Mot de passe modifié. Utilisez-le à votre prochaine connexion.";
        }
    } elseif ($action === 'email' && $email_modifiable) {
        $mail = mb_strtolower(trim((string)($_POST['email'] ?? '')));
        if (!filter_var($mail, FILTER_VALIDATE_EMAIL)) $err = "Adresse e-mail invalide.";
        elseif ($mail === mb_strtolower($u['email'])) $err = "C'est déjà votre adresse actuelle.";
        else {
            $x = $db->prepare("SELECT COUNT(*) FROM utilisateurs WHERE email = ? AND id <> ?");
            $x->execute([$mail, $uid]);
            if ($x->fetchColumn() > 0) $err = "Cette adresse est déjà utilisée par un autre compte.";
            else {
                $db->prepare("UPDATE utilisateurs SET email = ? WHERE id = ?")->execute([$mail, $uid]);
                // La fiche entreprise (entreprises et partenaires) garde la même adresse
                if (in_array($role, ['entreprise', 'partenariat'], true)) {
                    try { $db->prepare("UPDATE entreprises SET email = ? WHERE utilisateur_id = ?")->execute([$mail, $uid]); } catch (Throwable $e) {}
                }
                $_SESSION['user_email'] = $mail;
                $u['email'] = $mail;
                $ok = "Adresse e-mail modifiée. Connectez-vous désormais avec : $mail";
            }
        }
    }
    $_SESSION['compte_jeton'] = bin2hex(random_bytes(16));
}
$jeton = $_SESSION['compte_jeton'];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Mon compte — SupNum GPIS</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link rel="stylesheet" href="assets/theme.css">
<link rel="manifest" href="manifest.json">
<meta name="theme-color" content="#0d2461">
<link rel="icon" type="image/png" href="assets/icons/favicon-32.png">
<link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">
<script src="assets/pwa.js" defer></script>
<style>
:root{--bleu:#0d2461;--bleu2:#1a3a8f;--vert:#2db34a;--fond:#f0f4fb;--carte:#fff;--texte:#0d2461;--doux:#5a74b5;--bord:#d6def0;--champ:#f6f8fd}
[data-theme="dark"]{--fond:#0b1226;--carte:#131c36;--texte:#e6ecff;--doux:#9fb0d9;--bord:#26345c;--champ:#0f1730}
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Plus Jakarta Sans',system-ui,sans-serif;background:var(--fond);color:var(--texte);min-height:100vh}
.haut{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:14px 20px;max-width:760px;margin:0 auto}
.haut a,.haut button{color:var(--bleu2);font-weight:600;font-size:14px;text-decoration:none;background:none;border:0;cursor:pointer;font-family:inherit;display:inline-flex;align-items:center;gap:8px}
[data-theme="dark"] .haut a,[data-theme="dark"] .haut button{color:#c7d4f5}
.marque{display:flex;align-items:center;gap:10px;font-weight:800}
.marque img{width:34px;height:34px;border-radius:50%;border:2px solid var(--vert);background:#fff}
.page{max-width:760px;margin:0 auto;padding:6px 16px 40px}
.profil{display:flex;align-items:center;gap:16px;background:linear-gradient(135deg,#0d2461,#1a3a8f);color:#fff;border-radius:16px;padding:20px 22px;margin-bottom:18px}
.profil .av{width:56px;height:56px;border-radius:50%;background:var(--vert);display:flex;align-items:center;justify-content:center;font-size:22px;font-weight:800;flex-shrink:0}
.profil b{font-size:18px;display:block}
.profil small{opacity:.8;font-size:13px}
.onglets{display:flex;gap:8px;margin-bottom:14px;flex-wrap:wrap}
.onglets button{border:1.5px solid var(--bord);background:var(--carte);color:var(--doux);padding:9px 16px;border-radius:30px;font-weight:700;font-size:13px;cursor:pointer;font-family:inherit}
.onglets button.actif{background:var(--bleu2);border-color:var(--bleu2);color:#fff}
.carte{background:var(--carte);border:1px solid var(--bord);border-radius:16px;padding:22px}
.carte h2{font-size:17px;margin-bottom:4px}
.carte p.aide{font-size:13px;color:var(--doux);margin-bottom:16px}
.champ{margin-bottom:14px}
.champ label{display:block;font-size:13px;font-weight:700;margin-bottom:6px}
.champ .boite{position:relative}
.champ input{width:100%;padding:11px 42px 11px 13px;border:1.5px solid var(--bord);border-radius:10px;background:var(--champ);color:var(--texte);font-size:14px;font-family:inherit}
.champ input:focus{outline:none;border-color:var(--bleu2)}
.champ input[readonly]{opacity:.7}
.oeil{position:absolute;right:8px;top:50%;transform:translateY(-50%);background:none;border:0;color:var(--doux);cursor:pointer;padding:6px}
.regles{font-size:12px;color:var(--doux);margin:-6px 0 14px;display:flex;gap:12px;flex-wrap:wrap}
.regles span.okk{color:var(--vert);font-weight:700}
.btn{background:linear-gradient(135deg,#1a3a8f,#2db34a);color:#fff;border:0;padding:12px 20px;border-radius:10px;font-weight:700;font-size:14px;cursor:pointer;font-family:inherit;display:inline-flex;align-items:center;gap:8px}
.msg{padding:12px 14px;border-radius:10px;margin-bottom:14px;font-size:14px;display:flex;gap:10px;align-items:flex-start}
.msg.ok{background:#dcfce7;color:#166534}
.msg.err{background:#fee2e2;color:#991b1b}
.panneau{display:none}.panneau.actif{display:block}
</style>
</head>
<body>
<div class="haut">
  <a href="<?= $h($retour) ?>"><i class="fas fa-arrow-left"></i> Retour à mon espace</a>
  <div class="marque"><img src="logo.png" alt="Logo SupNum"> Mon compte</div>
  <button type="button" id="themeBtn" title="Thème"><i class="fas fa-moon"></i></button>
</div>
<div class="page">
  <div class="profil">
    <div class="av"><?= $h(mb_strtoupper(mb_substr($u['prenom'] ?: $u['nom'], 0, 1))) ?></div>
    <div><b><?= $h(trim($u['prenom'] . ' ' . $u['nom'])) ?></b><small><?= $h($roles_lib[$role] ?? $role) ?><?= $role === 'etudiant' ? ' · Matricule ' . $h(ie_matricule($db, $uid)) : '' ?> · <?= $h($u['email']) ?></small></div>
  </div>

  <?php if ($ok): ?><div class="msg ok"><i class="fas fa-check-circle"></i> <?= $h($ok) ?></div><?php endif; ?>
  <?php if ($err): ?><div class="msg err"><i class="fas fa-exclamation-circle"></i> <?= $h($err) ?></div><?php endif; ?>

  <div class="onglets">
    <button type="button" data-o="mdp" class="<?= $onglet === 'mdp' ? 'actif' : '' ?>"><i class="fas fa-key"></i> Mot de passe</button>
    <button type="button" data-o="email" class="<?= $onglet === 'email' ? 'actif' : '' ?>"><i class="fas fa-envelope"></i> Adresse e-mail</button>
  </div>

  <div class="carte panneau <?= $onglet === 'mdp' ? 'actif' : '' ?>" id="p-mdp">
    <h2>Changer mon mot de passe</h2>
    <p class="aide"><?= $role === 'etudiant' ? "Votre premier mot de passe vous a été donné par SupNum. Remplacez-le par un mot de passe personnel que vous seul connaissez." : "Choisissez un mot de passe que vous seul connaissez." ?></p>
    <form method="POST" autocomplete="off">
      <input type="hidden" name="action" value="mdp"><input type="hidden" name="jeton" value="<?= $h($jeton) ?>">
      <div class="champ"><label>Mot de passe actuel</label><div class="boite"><input type="password" name="actuel" required autocomplete="current-password"><button type="button" class="oeil"><i class="fas fa-eye"></i></button></div></div>
      <div class="champ"><label>Nouveau mot de passe</label><div class="boite"><input type="password" name="nouveau" id="nouveau" required minlength="<?= MDP_MIN ?>" autocomplete="new-password"><button type="button" class="oeil"><i class="fas fa-eye"></i></button></div></div>
      <div class="regles" id="regles"><span data-r="long">• <?= MDP_MIN ?> caractères minimum</span><span data-r="lettre">• une lettre</span><span data-r="chiffre">• un chiffre</span></div>
      <div class="champ"><label>Confirmer le nouveau mot de passe</label><div class="boite"><input type="password" name="confirmation" required autocomplete="new-password"><button type="button" class="oeil"><i class="fas fa-eye"></i></button></div></div>
      <button class="btn" type="submit"><i class="fas fa-save"></i> Enregistrer le mot de passe</button>
    </form>
  </div>

  <div class="carte panneau <?= $onglet === 'email' ? 'actif' : '' ?>" id="p-email">
    <h2>Adresse e-mail de connexion</h2>
    <?php if ($email_modifiable): ?>
    <p class="aide">C'est l'adresse avec laquelle vous vous connectez, et celle qui reçoit les e-mails de la plateforme.</p>
    <form method="POST" autocomplete="off">
      <input type="hidden" name="action" value="email"><input type="hidden" name="jeton" value="<?= $h($jeton) ?>">
      <div class="champ"><label>Adresse actuelle</label><div class="boite"><input type="text" value="<?= $h($u['email']) ?>" readonly></div></div>
      <div class="champ"><label>Nouvelle adresse</label><div class="boite"><input type="email" name="email" required></div></div>
      <div class="champ"><label>Mot de passe actuel (pour confirmer)</label><div class="boite"><input type="password" name="actuel" required autocomplete="current-password"><button type="button" class="oeil"><i class="fas fa-eye"></i></button></div></div>
      <button class="btn" type="submit"><i class="fas fa-save"></i> Enregistrer l'adresse</button>
    </form>
    <?php else: ?>
    <p class="aide">L'adresse des étudiants est fournie par SupNum (matricule@supnum.mr) et ne peut pas être modifiée. Pour toute correction, contactez l'administration.</p>
    <div class="champ"><label>Votre adresse</label><div class="boite"><input type="text" value="<?= $h($u['email']) ?>" readonly></div></div>
    <?php endif; ?>
  </div>
</div>
<script>
document.querySelectorAll('.onglets button').forEach(function (b) {
  b.addEventListener('click', function () {
    document.querySelectorAll('.onglets button').forEach(function (x) { x.classList.toggle('actif', x === b); });
    document.querySelectorAll('.panneau').forEach(function (p) { p.classList.toggle('actif', p.id === 'p-' + b.dataset.o); });
  });
});
document.querySelectorAll('.oeil').forEach(function (b) {
  b.addEventListener('click', function () { var i = b.parentNode.querySelector('input'); i.type = i.type === 'password' ? 'text' : 'password'; b.innerHTML = i.type === 'password' ? '<i class="fas fa-eye"></i>' : '<i class="fas fa-eye-slash"></i>'; });
});
var nv = document.getElementById('nouveau');
nv.addEventListener('input', function () {
  var v = nv.value, t = { long: v.length >= <?= MDP_MIN ?>, lettre: /[A-Za-z]/.test(v), chiffre: /\d/.test(v) };
  document.querySelectorAll('#regles span').forEach(function (s) { s.classList.toggle('okk', t[s.dataset.r]); });
});
var tb = document.getElementById('themeBtn');
function theme(d) { if (d) document.documentElement.setAttribute('data-theme', 'dark'); else document.documentElement.removeAttribute('data-theme'); tb.innerHTML = d ? '<i class="fas fa-sun"></i>' : '<i class="fas fa-moon"></i>'; }
try { theme(localStorage.getItem('supnum_theme') === 'dark'); } catch (e) {}
tb.addEventListener('click', function () { var d = document.documentElement.getAttribute('data-theme') !== 'dark'; theme(d); try { localStorage.setItem('supnum_theme', d ? 'dark' : 'light'); } catch (e) {} });
</script>
</body>
</html>
