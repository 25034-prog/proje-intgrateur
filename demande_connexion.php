<?php
session_start();
require_once 'config/database.php';
require_once 'config/demandes_compte.php';

$db = getDB();
dc_installer($db);
$message = '';
$error = '';
$old = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $old = $_POST;
    unset($old['mot_de_passe'], $old['confirme_mot_de_passe']);
    $error = dc_enregistrer($db, $_POST);
    if ($error === '') {
        $message = "Votre demande a été prise en compte. S'il s'agit d'une nouvelle adresse, l'administration SupNum va l'examiner et vous recevrez un e-mail dès que votre compte sera activé. Si un compte ou une demande existe déjà, consultez votre boîte e-mail.";
        $old = [];
    }
}
$v = fn($k) => htmlspecialchars($old[$k] ?? '', ENT_QUOTES, 'UTF-8');
$roleSel = $old['role'] ?? '';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Demande de compte — SupNum GPIS</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root {
  --blue-dark: #0d2461;
  --blue-main: #1a3a8f;
  --blue-light: #eef2fb;
  --green-main: #2db34a;
  --green-dark: #1a7a32;
  --bg: #f0f4fb;
  --surface: #ffffff;
  --border: #c8d4f0;
  --text: #0d2461;
  --text-sec: #1a3a8f;
  --text-muted: #5a74b5;
  --shadow: 0 2px 12px rgba(13,36,97,0.10);
  --shadow-lg: 0 8px 30px rgba(13,36,97,0.15);
  --radius: 14px;
  --radius-sm: 8px;
}
[data-theme="dark"] {
  --bg: #0a0f1a;
  --surface: #111827;
  --border: #2db34a;
  --text: #2db34a;
  --text-sec: #39d353;
  --text-muted: #1a7a32;
}
*,*::before,*::after { margin:0; padding:0; box-sizing:border-box; }
body {
  font-family: 'Inter', sans-serif;
  background: var(--bg);
  color: var(--text);
  transition: background .3s, color .3s;
  min-height: 100vh;
  display: flex;
  justify-content: center;
  align-items: center;
}
.container {
  width: 100%;
  max-width: 520px;
  margin: 40px auto;
  padding: 20px;
}
.card {
  background: var(--surface);
  border-radius: var(--radius);
  padding: 35px 30px;
  border: 1px solid var(--border);
  box-shadow: var(--shadow-lg);
}
.logo { font-size: 28px; font-weight: 800; text-align: center; margin-bottom: 10px; }
.logo span { color: var(--green-main); }
.subtitle { text-align: center; font-size: 13px; color: var(--text-muted); margin-bottom: 25px; }
.alert {
  padding: 12px 16px;
  border-radius: 12px;
  margin-bottom: 20px;
  font-size: 13px;
}
.alert-success { background: #d1fae5; color: #065f46; border: 1px solid #a7f3d0; }
.alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
.form-group { margin-bottom: 16px; }
.form-group label { display: block; font-size: 13px; font-weight: 600; color: var(--text-sec); margin-bottom: 5px; }
.form-group input, .form-group select {
  width: 100%;
  padding: 10px 12px;
  border: 1.5px solid var(--border);
  border-radius: var(--radius-sm);
  background: var(--bg);
  color: var(--text);
  font-family: inherit;
}
.form-group input:focus, .form-group select:focus {
  outline: none;
  border-color: var(--green-main);
}
.form-group .password-hint {
  display: block;
  font-size: 11px;
  color: var(--text-muted);
  margin-top: 4px;
}
.form-group textarea {
  width: 100%; padding: 10px 12px; border: 1.5px solid var(--border); border-radius: var(--radius-sm);
  background: var(--bg); color: var(--text); font-family: inherit; resize: vertical; min-height: 70px;
}
.form-group textarea:focus { outline: none; border-color: var(--green-main); }
.info-box {
  background: var(--blue-light); border: 1px solid var(--border); border-radius: var(--radius-sm);
  padding: 10px 14px; font-size: 12px; color: var(--text-sec); margin-bottom: 18px; line-height: 1.5;
}
.row-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
@media (max-width: 550px) { .row-2 { grid-template-columns: 1fr; } }
.btn {
  width: 100%;
  padding: 12px;
  background: linear-gradient(135deg, var(--blue-main), var(--green-main));
  border: none;
  border-radius: var(--radius-sm);
  color: white;
  font-size: 15px;
  font-weight: 600;
  cursor: pointer;
  transition: all .3s;
}
.btn:hover { transform: translateY(-2px); box-shadow: var(--shadow-lg); }
.links { text-align: center; margin-top: 20px; padding-top: 20px; border-top: 1px solid var(--border); }
.links a { color: var(--blue-main); text-decoration: none; font-size: 13px; }
.links a:hover { color: var(--green-main); }
.theme-toggle {
  position: fixed; top: 20px; right: 20px;
  width: 42px; height: 42px;
  border-radius: 50%;
  background: var(--surface);
  border: 1px solid var(--border);
  cursor: pointer;
  font-size: 18px;
  color: var(--text);
  transition: all .3s;
  z-index: 100;
  box-shadow: var(--shadow);
}
.theme-toggle:hover { transform: scale(1.1); background: var(--blue-light); }
@media (max-width: 550px) {
  .container { padding: 10px; margin: 10px; }
  .card { padding: 20px; }
}
</style>
    <link rel="stylesheet" href="assets/theme.css">
<link rel="manifest" href="manifest.json">
<meta name="theme-color" content="#0d2461">
<link rel="icon" type="image/png" href="assets/icons/favicon-32.png">
<link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">
<script src="assets/pwa.js" defer></script>
</head>
<body>

<button class="theme-toggle" id="themeToggle"><i class="fas fa-moon"></i></button>

<div class="container">
  <div class="card">
    <div class="logo">Sup<span>Num</span></div>
    <div class="subtitle">Demande de création de compte</div>

    <?php if ($message): ?>
      <div class="alert alert-success"><?= htmlspecialchars($message) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
      <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <div class="info-box">
      <i class="fas fa-info-circle"></i>
      Réservé aux <b>enseignants</b>, <b>entreprises</b> et <b>organisations partenaires</b>.
      Les <b>étudiants</b> n'ont pas besoin de faire de demande : leur compte est créé par l'administration.
    </div>

    <?php if (!$message): ?>
    <form method="POST" action="">
      <div class="form-group">
        <label>Je suis *</label>
        <select name="role" id="role" required>
          <option value="">Sélectionnez…</option>
          <?php foreach (dc_roles() as $r => $lib): ?>
            <option value="<?= $r ?>" <?= $roleSel === $r ? 'selected' : '' ?>><?= htmlspecialchars($lib) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group" id="blocOrg" style="display:none;">
        <label id="labelOrg">Organisation *</label>
        <input type="text" name="organisation" id="organisation" value="<?= $v('organisation') ?>" placeholder="Nom de l'organisation">
      </div>
      <div class="row-2">
        <div class="form-group">
          <label>Nom *</label>
          <input type="text" name="nom" value="<?= $v('nom') ?>" placeholder="Votre nom" required>
        </div>
        <div class="form-group">
          <label>Prénom *</label>
          <input type="text" name="prenom" value="<?= $v('prenom') ?>" placeholder="Votre prénom" required>
        </div>
      </div>
      <div class="form-group">
        <label>Email *</label>
        <input type="email" name="email" value="<?= $v('email') ?>" placeholder="exemple@organisation.mr" required>
      </div>
      <div class="row-2">
        <div class="form-group">
          <label id="labelFonction">Fonction</label>
          <input type="text" name="fonction" id="fonction" value="<?= $v('fonction') ?>" placeholder="Ex. : Directeur SI">
        </div>
        <div class="form-group">
          <label>Téléphone</label>
          <input type="tel" name="telephone" value="<?= $v('telephone') ?>" placeholder="+222 …">
        </div>
      </div>
      <div class="form-group">
        <label>Message (facultatif)</label>
        <textarea name="message" placeholder="Pourquoi souhaitez-vous un compte ?"><?= $v('message') ?></textarea>
      </div>
      <div class="form-group">
        <label>Mot de passe *</label>
        <input type="password" name="mot_de_passe" autocomplete="new-password" placeholder="Définissez votre mot de passe" required minlength="6">
        <span class="password-hint">Minimum 6 caractères — vous l'utiliserez après validation du compte.</span>
      </div>
      <div class="form-group">
        <label>Confirmer le mot de passe *</label>
        <input type="password" name="confirme_mot_de_passe" autocomplete="new-password" placeholder="Confirmez votre mot de passe" required minlength="6">
      </div>
      <button type="submit" class="btn"><i class="fas fa-paper-plane"></i> Envoyer la demande</button>
    </form>
    <?php endif; ?>

    <div class="links">
      <a href="login.php"><i class="fas fa-arrow-left"></i> Retour à la connexion</a>
    </div>
  </div>
</div>

<script>
(function () {
  const role = document.getElementById('role');
  if (!role) return;
  const bloc = document.getElementById('blocOrg'), org = document.getElementById('organisation');
  const lOrg = document.getElementById('labelOrg'), lFct = document.getElementById('labelFonction'), fct = document.getElementById('fonction');
  function maj() {
    const r = role.value;
    const besoinOrg = (r === 'entreprise' || r === 'partenariat');
    bloc.style.display = besoinOrg ? '' : 'none';
    org.required = besoinOrg;
    lOrg.textContent = r === 'entreprise' ? "Nom de l'entreprise *" : "Nom de l'organisation partenaire *";
    lFct.textContent = r === 'enseignant' ? 'Spécialité' : 'Fonction';
    fct.placeholder  = r === 'enseignant' ? 'Ex. : Réseaux, IA…' : 'Ex. : Directeur SI';
  }
  role.addEventListener('change', maj); maj();
})();
const themeToggle = document.getElementById('themeToggle');
const savedTheme = localStorage.getItem('supnum_theme');
if (savedTheme === 'dark') {
  document.documentElement.setAttribute('data-theme', 'dark');
  themeToggle.innerHTML = '<i class="fas fa-sun"></i>';
}
themeToggle.addEventListener('click', () => {
  const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
  if (isDark) {
    document.documentElement.removeAttribute('data-theme');
    localStorage.setItem('supnum_theme', 'light');
    themeToggle.innerHTML = '<i class="fas fa-moon"></i>';
  } else {
    document.documentElement.setAttribute('data-theme', 'dark');
    localStorage.setItem('supnum_theme', 'dark');
    themeToggle.innerHTML = '<i class="fas fa-sun"></i>';
  }
});
</script>
</body>
</html>