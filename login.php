<?php
// ============================================================
// login.php - Connexion avec base de données
// ============================================================
session_start();
require_once 'config/database.php';

// Vérifier si l'utilisateur est déjà connecté
if (isset($_SESSION['user_id'])) {
    $role = $_SESSION['user_role'];
    $redirects = [
        'administrateur' => 'admin/dashboard.php',
        'enseignant' => 'enseignant/dashboard.php',
        'etudiant' => 'etudiant/dashboard.php',
        'entreprise' => 'entreprise/dashboard.php',
        'partenariat' => 'partenariat/dashboard.php',
        'direction' => 'direction/dashboard.php'
    ];
    header('Location: ' . ($redirects[$role] ?? 'index.php'));
    exit;
}

$error = '';
$db = getDB();

if (!empty($_SESSION['session_expiree'])) {   // déconnexion automatique (voir config/database.php)
    $error = "Votre session a expiré après 30 minutes d'inactivité. Reconnectez-vous.";
    unset($_SESSION['session_expiree']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if (empty($email) || empty($password)) {
        $error = "Veuillez remplir tous les champs.";
    } else {
        try {
            // 1. Vérifier si l'utilisateur existe avec cet email
            $stmt = $db->prepare("SELECT * FROM utilisateurs WHERE email = ?");
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if (!$user) {
                // Même message que pour un mauvais mot de passe : on ne révèle pas quels e-mails sont inscrits.
                $error = "Email ou mot de passe incorrect.";
                // Demande de compte en attente ou refusée ? On l'indique seulement si le mot de passe de la demande est bon.
                try {
                    $stD = $db->prepare("SELECT statut, mot_de_passe FROM demandes_compte WHERE email = ? ORDER BY date_demande DESC, id DESC LIMIT 1");
                    $stD->execute([$email]);
                    $demande = $stD->fetch();
                    if ($demande && password_verify($password, $demande['mot_de_passe'])) {
                        if ($demande['statut'] === 'en_attente') $error = "Votre demande de compte est en cours de validation par l'administration.";
                        elseif ($demande['statut'] === 'refusee') $error = "Votre demande de compte a été refusée. Contactez l'administration SupNum.";
                    }
                } catch (Exception $e) { /* table absente : message par défaut */ }
            } else {
                // 2. Vérifier le mot de passe
                if (!password_verify($password, $user['password'])) {
                    $error = "Email ou mot de passe incorrect.";
                } else {
                    // 3. Vérifier si le compte est actif (si la colonne is_active existe)
                    if (isset($user['is_active']) && $user['is_active'] == 0) {
                        $error = "Votre compte est désactivé. Contactez l'administrateur.";
                    } else {
                        // 4. Connexion réussie
                        session_regenerate_id(true);   // nouvelle session à chaque connexion
                        $_SESSION['user_id'] = $user['id'];
                        $_SESSION['user_email'] = $user['email'];
                        $_SESSION['user_nom'] = $user['nom'];
                        $_SESSION['user_prenom'] = $user['prenom'];
                        $_SESSION['user_role'] = $user['role'];
                        $_SESSION['user_photo'] = $user['photo'] ?? null;

                        // Journalisation
                        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
                        $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
                        $stmtLog = $db->prepare("INSERT INTO historique_connexions (utilisateur_id, ip_address, user_agent) VALUES (?, ?, ?)");
                        $stmtLog->execute([$user['id'], $ip, $user_agent]);

                        // Redirection selon le rôle
                        $redirects = [
                            'administrateur' => 'admin/dashboard.php',
                            'enseignant' => 'enseignant/dashboard.php',
                            'etudiant' => 'etudiant/dashboard.php',
                            'entreprise' => 'entreprise/dashboard.php',
        'partenariat' => 'partenariat/dashboard.php',
        'direction' => 'direction/dashboard.php'
                        ];
                        header('Location: ' . ($redirects[$user['role']] ?? 'index.php'));
                        exit;
                    }
                }
            }
        } catch (PDOException $e) {
            // En développement, afficher l'erreur réelle pour déboguer
            $error = "Erreur technique : " . msg_erreur($e);
        }
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Connexion — SupNum GPIS</title>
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
            position: relative;
        }
        body::before {
            content: '';
            position: fixed;
            top: -150px;
            left: -150px;
            width: 400px;
            height: 400px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(45,179,74,0.08) 0%, transparent 70%);
            pointer-events: none;
        }
        body::after {
            content: '';
            position: fixed;
            bottom: -150px;
            right: -150px;
            width: 400px;
            height: 400px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(26,58,143,0.08) 0%, transparent 70%);
            pointer-events: none;
        }
        .container {
            width: 100%;
            max-width: 480px;
            margin: 40px auto;
            padding: 40px 30px;
            text-align: center;
            position: relative;
            z-index: 1;
        }
        .login-card {
            background: var(--surface);
            border-radius: var(--radius);
            padding: 35px 30px;
            border: 1px solid var(--border);
            box-shadow: var(--shadow-lg);
        }
        .logo-container {
            margin-bottom: 20px;
            display: flex;
            justify-content: center;
        }
        .logo-container img {
            width: 130px;
            height: 130px;
            border-radius: 50%;
            object-fit: cover;
            display: block;
            border: 3px solid var(--green-main);
            background: #ffffff;
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
        }
        [data-theme="dark"] .logo-container img {
            border-color: var(--blue-main);
            background: #1a1a2e;
            box-shadow: 0 4px 15px rgba(0,0,0,0.3);
        }
        .login-title { font-size: 24px; font-weight: 700; color: var(--text); margin-bottom: 6px; }
        .login-subtitle { font-size: 13px; color: var(--text-muted); margin-bottom: 25px; }
        .alert {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 12px 16px;
            border-radius: 12px;
            font-size: 13px;
            margin-bottom: 20px;
            text-align: left;
        }
        .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
        .alert-success { background: #d1fae5; color: #065f46; border: 1px solid #a7f3d0; }
        .form-group { margin-bottom: 20px; text-align: left; }
        .form-group label { display: block; font-size: 13px; font-weight: 600; color: var(--text-sec); margin-bottom: 6px; }
        .input-group { position: relative; }
        .input-group i {
            position: absolute;
            left: 14px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--text-muted);
            font-size: 16px;
        }
        .input-group input {
            width: 100%;
            padding: 12px 12px 12px 45px;
            border: 1.5px solid var(--border);
            border-radius: var(--radius-sm);
            background: var(--bg);
            color: var(--text);
            font-size: 14px;
            font-family: inherit;
            transition: all 0.3s;
        }
        .input-group input:focus {
            outline: none;
            border-color: var(--green-main);
            box-shadow: 0 0 0 3px rgba(45,179,74,0.1);
        }
        .btn-login {
            width: 100%;
            padding: 14px;
            background: linear-gradient(135deg, var(--blue-main), var(--green-main));
            border: none;
            border-radius: var(--radius-sm);
            color: white;
            font-size: 15px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            margin-top: 10px;
        }
        .btn-login:hover { transform: translateY(-2px); box-shadow: var(--shadow-lg); }
        .btn-guide { display:flex; align-items:center; gap:12px; text-align:left; margin-top:16px; padding:12px 14px; border:1.5px dashed var(--border, #d6def0); border-radius:12px; text-decoration:none; color:inherit; transition:border-color .2s, background .2s, transform .2s; }
        .btn-guide:hover { border-color:#2db34a; background:rgba(45,179,74,.06); transform:translateY(-1px); }
        .btn-guide .bg-ico { width:40px; height:40px; border-radius:10px; background:linear-gradient(135deg,#0d2461,#1a3a8f); color:#fff; display:flex; align-items:center; justify-content:center; flex-shrink:0; }
        .btn-guide b { display:block; font-size:14px; color:#1a3a8f; }
        [data-theme="dark"] .btn-guide b { color:#c7d4f5; }
        .btn-guide small { display:block; font-size:11.5px; opacity:.7; }
        .links {
            margin-top: 25px;
            padding-top: 20px;
            border-top: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 10px;
        }
        .links a { color: var(--blue-main); text-decoration: none; font-size: 13px; }
        .links a:hover { color: var(--green-main); }
        .demo-accounts {
            margin-top: 20px;
            padding-top: 15px;
            border-top: 1px solid var(--border);
            font-size: 12px;
            color: var(--text-muted);
        }
        .demo-accounts .account {
            display: inline-block;
            margin: 3px 8px;
            padding: 2px 10px;
            border-radius: 12px;
            background: var(--blue-light);
            font-size: 11px;
            color: var(--blue-main);
        }
        .theme-toggle {
            position: fixed;
            top: 20px;
            right: 20px;
            width: 42px;
            height: 42px;
            border-radius: 50%;
            background: var(--surface);
            border: 1px solid var(--border);
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            color: var(--text);
            transition: all 0.3s;
            z-index: 100;
            box-shadow: var(--shadow);
        }
        .theme-toggle:hover { transform: scale(1.1); background: var(--blue-light); }
        @media (max-width: 550px) {
            .container { padding: 20px; margin: 20px; }
            .login-card { padding: 25px 20px; }
            .logo-container img { width: 100px; height: 100px; }
        }
        .num { color: var(--green-main); }
        [data-theme="dark"] .num { color: var(--blue-main); }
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
        <div class="login-card">
            <div class="logo-container">
                <img src="logo.png" alt="Logo SupNum - Institut Supérieur du Numérique">
            </div>
            <div style="margin-bottom:10px;">
                <div style="font-size:28px;font-weight:800;color:var(--blue-dark);">
                    Sup<span class="num">Num</span> GPIS
                </div>
                <div style="font-size:11px;color:var(--text-muted);">Gestion des Projets Intégrateurs et des Stages</div>
            </div>
            <h2 class="login-title">Connexion</h2>
            <p class="login-subtitle">Accédez à votre espace</p>
            <?php if ($error): ?>
                <div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($error) ?></div>
            <?php endif; ?>
            <form method="POST" action="">
                <div class="form-group">
                    <label>Email</label>
                    <div class="input-group">
                        <i class="fas fa-envelope"></i>
                        <input type="email" name="email" placeholder="exemple@supnum.mr" value="<?= isset($_POST['email']) ? htmlspecialchars($_POST['email']) : '' ?>" required>
                    </div>
                </div>
                <div class="form-group">
                    <label>Mot de passe</label>
                    <div class="input-group">
                        <i class="fas fa-lock"></i>
                        <input type="password" name="password" placeholder="••••••••" required>
                    </div>
                </div>
                <button type="submit" class="btn-login"><i class="fas fa-sign-in-alt"></i> Se connecter</button>
            </form>
            <div class="links" style="justify-content:center;flex-direction:column;align-items:center;gap:4px;">
                <a href="demande_connexion.php"><i class="fas fa-user-plus"></i> Pas encore de compte ? Faire une demande</a>
                <small style="font-size:11px;color:var(--text-muted);">Enseignants, entreprises et organisations partenaires</small>
            </div>
            <button type="button" id="btnInstaller" class="btn-guide btn-installer" style="display:none;width:100%;background:none;font-family:inherit;cursor:pointer;">
                <span class="bg-ico" style="background:linear-gradient(135deg,#1a7a32,#2db34a);"><i class="fas fa-mobile-alt"></i></span>
                <span><b>Installer l'application</b><small>SupNum GPIS sur votre téléphone ou ordinateur</small></span>
                <i class="fas fa-download" style="margin-left:auto;opacity:.6;"></i>
            </button>
            <div id="aideInstaller" style="display:none;text-align:left;font-size:12.5px;line-height:1.55;margin-top:8px;padding:10px 12px;border-radius:10px;background:rgba(45,179,74,.08);">
                <b>Sur iPhone / iPad (Safari) :</b> touchez le bouton <b>Partager</b> <i class="fas fa-arrow-up-from-bracket"></i>, puis <b>« Sur l'écran d'accueil »</b>.<br>
                <b>Sur Android (Chrome) :</b> menu <b>⋮</b>, puis <b>« Installer l'application »</b>.
            </div>
           
            
        
    </div>
    <script>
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