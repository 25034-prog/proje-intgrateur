<?php
/**
 * Conventions de STAGE (tripartite : SUPNUM – entreprise – étudiant).
 * Signées électroniquement par l'administrateur et par l'entreprise, puis publiées chez l'étudiant
 * qui l'imprime et la signe à la main.
 * Statuts : en_attente → publiee → signee (scan déposé) → archivee.
 */
require_once __DIR__ . '/convention.php';   // conv_dossier(), conv_img_data(), conv_reglage_img()

function cs_installer(PDO $db): void {
    static $fait = false; if ($fait) return; $fait = true;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS conventions_stage (
            id INT AUTO_INCREMENT PRIMARY KEY,
            stage_admin_id INT NOT NULL,
            statut ENUM('en_attente','publiee','signee','archivee') NOT NULL DEFAULT 'en_attente',
            date_debut DATE DEFAULT NULL,
            date_fin DATE DEFAULT NULL,
            sujet TEXT DEFAULT NULL,
            tuteur_nom VARCHAR(150) DEFAULT NULL,
            tuteur_email VARCHAR(150) DEFAULT NULL,
            tuteur_tel VARCHAR(40) DEFAULT NULL,
            gratification VARCHAR(150) NOT NULL DEFAULT 'Aucune',
            signataire_supnum VARCHAR(150) NOT NULL,
            date_creation DATETIME DEFAULT CURRENT_TIMESTAMP,
            date_publication DATETIME DEFAULT NULL,
            date_archivage DATETIME DEFAULT NULL,
            sig_admin_par VARCHAR(150) DEFAULT NULL,
            sig_admin_date DATETIME DEFAULT NULL,
            sig_admin_ip VARCHAR(45) DEFAULT NULL,
            sig_admin_img VARCHAR(80) DEFAULT NULL,
            sig_admin_tampon VARCHAR(80) DEFAULT NULL,
            sig_ent_par VARCHAR(150) DEFAULT NULL,
            sig_ent_date DATETIME DEFAULT NULL,
            sig_ent_ip VARCHAR(45) DEFAULT NULL,
            fichier_signe VARCHAR(120) DEFAULT NULL,
            nom_original VARCHAR(200) DEFAULT NULL,
            taille INT DEFAULT NULL,
            date_depot DATETIME DEFAULT NULL,
            UNIQUE KEY uq_stage (stage_admin_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e) { /* silencieux */ }
    // Tables créées par une version précédente : ajout des colonnes « entreprise » si absentes
    try {
        $ex = $db->query("SHOW COLUMNS FROM conventions_stage")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['sig_ent_par' => 'VARCHAR(150) DEFAULT NULL', 'sig_ent_date' => 'DATETIME DEFAULT NULL', 'sig_ent_ip' => 'VARCHAR(45) DEFAULT NULL', 'sig_ent_img' => 'VARCHAR(80) DEFAULT NULL', 'sig_ent_tampon' => 'VARCHAR(80) DEFAULT NULL', 'sig_etu_par' => 'VARCHAR(150) DEFAULT NULL', 'sig_etu_date' => 'DATETIME DEFAULT NULL', 'sig_etu_ip' => 'VARCHAR(45) DEFAULT NULL', 'sig_etu_img' => 'VARCHAR(80) DEFAULT NULL'] as $n => $def)
            if (!in_array($n, $ex, true)) $db->exec("ALTER TABLE conventions_stage ADD COLUMN $n $def");
    } catch (Exception $e) { /* silencieux */ }
}

function cs_statuts(): array {
    return ['en_attente' => ['En cours de signature', 'badge-warning'], 'publiee' => ['Publiée', 'badge-info'],
            'signee' => ['Signée par l\'étudiant', 'badge-success'], 'archivee' => ['Archivée', 'badge-purple']];
}
function cs_ref(int $id): string { return 'CSTG-' . date('Y') . '-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT); }

/** Convention + stage + étudiant + entreprise + encadrant. */
function cs_get(PDO $db, int $id): ?array {
    $st = $db->prepare("SELECT cs.*, sa.etudiant_id, sa.entreprise_id, sa.type_stage, sa.enseignant_id,
            e.matricule, e.filiere, e.niveau, e.utilisateur_id AS etu_uid, ue.nom AS etu_nom, ue.prenom AS etu_prenom, ue.email AS etu_email,
            en.nom_entreprise, en.adresse AS ent_adresse, en.responsable AS ent_responsable, en.utilisateur_id AS ent_uid,
            ens.utilisateur_id AS ens_uid, uens.nom AS ens_nom, uens.prenom AS ens_prenom
        FROM conventions_stage cs
        JOIN stages_admin sa ON sa.id = cs.stage_admin_id
        JOIN etudiants e ON e.id = sa.etudiant_id
        JOIN utilisateurs ue ON ue.id = e.utilisateur_id
        LEFT JOIN entreprises en ON en.id = sa.entreprise_id
        LEFT JOIN enseignants ens ON ens.id = sa.enseignant_id
        LEFT JOIN utilisateurs uens ON uens.id = ens.utilisateur_id
        WHERE cs.id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function cs_notifier(PDO $db, ?int $uid, string $titre, string $msg, string $lien): void {
    if (!$uid) return;
    $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu, lien) VALUES (?, 'general', ?, ?, 0, ?)")->execute([$uid, $titre, $msg, $lien]);
    if (in_array($titre, ['Convention de stage à signer', 'Convention de stage signée', 'Convention de stage disponible'], true)) {
        cs_envoyer_mail($db, (int)$db->lastInsertId(), $uid, $titre, $msg);
    }
}
/**
 * Envoie tout de suite l'e-mail d'une notification de convention de stage (seulement celui-là, pas le reste de la file).
 * En cas d'échec, il reste « en attente » dans mail_file et la file le réessaiera. Ne bloque jamais l'action.
 */
function cs_envoyer_mail(PDO $db, int $notif_id, int $uid, string $titre, string $msg): void {
    static $panne = false;   // après un échec, on n'attend pas le serveur de messagerie pour chaque destinataire
    try {
        require_once __DIR__ . '/mailer.php';
        mail_installer($db);
        if (!mail_actifs($db)) return;
        $st = $db->prepare("SELECT email, prenom, nom FROM utilisateurs WHERE id = ?");
        $st->execute([$uid]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u || !filter_var($u['email'], FILTER_VALIDATE_EMAIL)) return;
        $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $sujet = 'SupNum GPIS — ' . $titre;
        $corps = '<div style="font-family:Arial,sans-serif;font-size:14px;color:#0d2461;">'
               . '<p>Bonjour ' . $h(trim($u['prenom'] . ' ' . $u['nom'])) . ',</p>'
               . '<p><b>' . $h($titre) . '</b></p><p>' . nl2br($h($msg)) . '</p>'
               . '<p style="color:#5a74b5;font-size:12px;">Connectez-vous à la plateforme SupNum GPIS pour plus de détails.<br>— SupNum GPIS (message automatique)</p></div>';
        $db->prepare("INSERT IGNORE INTO mail_file (notification_id, destinataire, sujet, corps) VALUES (?, ?, ?, ?)")
           ->execute([$notif_id, $u['email'], $sujet, $corps]);
        $id = (int)$db->lastInsertId();
        if (!$id || $panne) return;
        if (!function_exists('jury_envoyer_email')) require_once __DIR__ . '/jury.php';
        if (jury_envoyer_email($u['email'], $sujet, $corps)) {
            $db->prepare("UPDATE mail_file SET statut = 'envoye', essais = 1, date_envoi = NOW() WHERE id = ?")->execute([$id]);
        } else {
            $panne = true;
            $db->prepare("UPDATE mail_file SET essais = 1, erreur = ? WHERE id = ?")->execute([mb_substr((string)jury_derniere_erreur(), 0, 250), $id]);
        }
    } catch (Throwable $e) {
        error_log('SupNum - e-mail convention de stage : ' . $e->getMessage());
    }
}
function cs_notifier_admins(PDO $db, string $titre, string $msg): void {
    foreach ($db->query("SELECT id FROM utilisateurs WHERE role = 'administrateur'")->fetchAll(PDO::FETCH_COLUMN) as $aid) cs_notifier($db, (int)$aid, $titre, $msg, 'conventions_stage.php');
}

/** Dès que l'administrateur ET l'enseignant ont signé : la convention est publiée chez l'étudiant. */
function cs_verifier_publication(PDO $db, int $id): void {
    $c = cs_get($db, $id);
    if (!$c || $c['statut'] !== 'en_attente' || empty($c['sig_admin_date']) || empty($c['sig_ent_date'])) return;
    $db->prepare("UPDATE conventions_stage SET statut = 'publiee', date_publication = NOW() WHERE id = ?")->execute([$id]);
    cs_notifier($db, (int)$c['etu_uid'], 'Convention de stage disponible', "Votre convention de stage (" . cs_ref($id) . ") est signée par SUPNUM et par l'entreprise. Ouvrez la rubrique Convention de stage pour l'imprimer.", 'convention_stage.php');
    cs_notifier_admins($db, 'Convention de stage publiée', "La convention de stage de " . $c['etu_prenom'] . ' ' . $c['etu_nom'] . ' (' . $c['matricule'] . ") est signée par SUPNUM et l'entreprise et publiée chez l'étudiant.");
}

function cs_signer_admin(PDO $db, array $c, string $nom): string {
    if ($c['statut'] !== 'en_attente') return "Action impossible sur cette convention.";
    if (!empty($c['sig_admin_date'])) return "Vous avez déjà signé cette convention.";
    $nom = trim($nom);
    if (mb_strlen($nom) < 3) return "Indiquez le nom du signataire SUPNUM.";
    $img = [];
    foreach (['signature', 'tampon'] as $t) {
        $img[$t] = null; $src = conv_reglage_img($t);
        if ($src) { $dst = 'cs' . (int)$c['id'] . '_' . $t . '.' . pathinfo($src, PATHINFO_EXTENSION); if (@copy(conv_dossier() . $src, conv_dossier() . $dst)) $img[$t] = $dst; }
    }
    $db->prepare("UPDATE conventions_stage SET sig_admin_par = ?, sig_admin_date = NOW(), sig_admin_ip = ?, sig_admin_img = ?, sig_admin_tampon = ? WHERE id = ?")
       ->execute([mb_substr($nom, 0, 150), $_SERVER['REMOTE_ADDR'] ?? null, $img['signature'], $img['tampon'], (int)$c['id']]);
    cs_verifier_publication($db, (int)$c['id']);
    return '';
}

function cs_signer_ent(PDO $db, array $c, string $nom, bool $accepte, array $files = []): string {
    if ($c['statut'] !== 'en_attente') return "Cette convention ne peut plus être signée.";
    if (!empty($c['sig_ent_date'])) return "Vous avez déjà signé cette convention.";
    if (!$accepte) return "Cochez la case pour confirmer que vous avez lu et accepté la convention.";
    $nom = trim($nom);
    if (mb_strlen($nom) < 3) return "Tapez votre nom complet pour signer.";
    $img = [];
    foreach (['signature', 'tampon'] as $t) {
        [$fn, $err] = conv_img_signataire($files[$t] ?? [], 'cse' . (int)$c['id'] . '_' . $t);
        if ($err) return ucfirst($t) . ' : ' . $err;
        if (!$fn && isset($_SESSION['user_id'])) { require_once __DIR__ . '/signature_perso.php'; $fn = sp_copier((int)$_SESSION['user_id'], 'entreprise', $t, 'cse' . (int)$c['id'] . '_' . $t); }
        $img[$t] = $fn;
    }
    $db->prepare("UPDATE conventions_stage SET sig_ent_par = ?, sig_ent_date = NOW(), sig_ent_ip = ?, sig_ent_img = ?, sig_ent_tampon = ? WHERE id = ?")
       ->execute([mb_substr($nom, 0, 150), $_SERVER['REMOTE_ADDR'] ?? null, $img['signature'], $img['tampon'], (int)$c['id']]);
    cs_verifier_publication($db, (int)$c['id']);
    return '';
}

/** Signature électronique de l'étudiant (nom tapé + image de signature facultative ou enregistrée). */
function cs_signer_etu(PDO $db, array $c, string $nom, bool $accepte, array $files = []): string {
    if ($c['statut'] !== 'publiee') return "Cette convention ne peut pas être signée électroniquement (déjà signée ou pas encore publiée).";
    if (!$accepte) return "Cochez la case pour confirmer que vous avez lu et accepté la convention.";
    $nom = trim($nom);
    if (mb_strlen($nom) < 3) return "Tapez votre nom complet pour signer.";
    $prefix = 'cst' . (int)$c['id'] . '_signature';
    [$fn, $err] = conv_img_signataire($files['signature'] ?? [], $prefix);
    if ($err) return 'Signature : ' . $err;
    if (!$fn && isset($_SESSION['user_id'])) { require_once __DIR__ . '/signature_perso.php'; $fn = sp_copier((int)$_SESSION['user_id'], 'etudiant', 'signature', $prefix); }
    $db->prepare("UPDATE conventions_stage SET statut = 'signee', sig_etu_par = ?, sig_etu_date = NOW(), sig_etu_ip = ?, sig_etu_img = ? WHERE id = ?")
       ->execute([mb_substr($nom, 0, 150), $_SERVER['REMOTE_ADDR'] ?? null, $fn, (int)$c['id']]);
    cs_notifier_admins($db, 'Convention de stage signée', $c['etu_prenom'] . ' ' . $c['etu_nom'] . ' (' . $c['matricule'] . ") a signé électroniquement sa convention de stage.");
    return '';
}

/** Scan de la convention signée à la main par l'entreprise et l'étudiant (déposé par l'étudiant). */
function cs_enregistrer_signe(PDO $db, int $id, array $f): string {
    $c = cs_get($db, $id);
    if (!$c) return "Convention introuvable.";
    if (!in_array($c['statut'], ['publiee', 'signee'], true)) return "Le dépôt n'est possible que pour une convention publiée.";
    if (empty($f['name']) || ($f['error'] ?? 4) !== UPLOAD_ERR_OK) return "Choisissez le document signé (PDF, JPG ou PNG).";
    if ($f['size'] > CONV_TAILLE_MAX) return "Fichier trop lourd (10 Mo maximum).";
    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['pdf', 'jpg', 'jpeg', 'png'], true)) return "Format refusé : PDF, JPG ou PNG uniquement.";
    $nom = 'cs_' . bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], conv_dossier() . $nom)) return "Échec de l'enregistrement du fichier.";
    if (!empty($c['fichier_signe'])) @unlink(conv_dossier() . basename($c['fichier_signe']));
    $db->prepare("UPDATE conventions_stage SET statut = 'signee', fichier_signe = ?, nom_original = ?, taille = ?, date_depot = NOW() WHERE id = ?")
       ->execute([$nom, basename($f['name']), (int)$f['size'], $id]);
    cs_notifier_admins($db, 'Convention de stage signée', $c['etu_prenom'] . ' ' . $c['etu_nom'] . ' (' . $c['matricule'] . ") a déposé sa convention de stage signée.");
    return '';
}

function cs_telecharger(array $c): void {
    $chemin = conv_dossier() . basename((string)$c['fichier_signe']);
    if (empty($c['fichier_signe']) || !is_file($chemin)) { http_response_code(404); exit('Fichier introuvable.'); }
    $ext = strtolower(pathinfo($chemin, PATHINFO_EXTENSION));
    $types = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];
    header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
    header('Content-Disposition: attachment; filename="' . cs_ref((int)$c['id']) . '-signee.' . $ext . '"');
    header('Content-Length: ' . filesize($chemin));
    readfile($chemin);
    exit;
}

function cs_supprimer_fichiers(array $c): void {
    foreach (['signature', 'tampon'] as $t) foreach (['png', 'jpg', 'jpeg'] as $x) { @unlink(conv_dossier() . 'cst' . (int)$c['id'] . '_' . $t . '.' . $x); @unlink(conv_dossier() . 'cs' . (int)$c['id'] . '_' . $t . '.' . $x); @unlink(conv_dossier() . 'cse' . (int)$c['id'] . '_' . $t . '.' . $x); }
    if (!empty($c['fichier_signe'])) @unlink(conv_dossier() . basename($c['fichier_signe']));
}

/** Document imprimable A4. */
function cs_document_html(array $c, string $retour, bool $auto = false): string {
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $d = fn($v) => $v ? date('d/m/Y', strtotime($v)) : '____ / ____ / ________';
    $etu = trim($c['etu_prenom'] . ' ' . $c['etu_nom']);
    $ens = trim(($c['ens_prenom'] ?? '') . ' ' . ($c['ens_nom'] ?? ''));
    $type = $c['type_stage'] === 'S6' ? 'S6 (fin de licence)' : 'S4';
    $grat = trim((string)$c['gratification']);
    $gratTxt = ($grat === '' || stripos($grat, 'aucune') === 0)
        ? "Le stage n'ouvre droit à aucune gratification."
        : "L'entreprise verse à l'étudiant une gratification de : " . $grat . ".";
    $sigA = !empty($c['sig_admin_date']); $sigE = !empty($c['sig_ent_date']);
    $imgS = $sigA ? conv_img_data($c['sig_admin_img'] ?? null) : ''; $imgT = $sigA ? conv_img_data($c['sig_admin_tampon'] ?? null) : '';
    ob_start(); ?>
<!DOCTYPE html>
<html lang="fr"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e(cs_ref((int)$c['id'])) ?> — Convention de stage</title>
<style>
 body { font-family: Georgia, 'Times New Roman', serif; color:#111; background:#e9edf5; margin:0; }
 .bar { position:sticky; top:0; background:#0d2461; color:#fff; padding:10px 18px; display:flex; gap:10px; align-items:center; font-family:Arial,sans-serif; flex-wrap:wrap; }
 .bar a, .bar button { background:#2db34a; color:#fff; border:none; border-radius:8px; padding:8px 14px; font-weight:700; cursor:pointer; text-decoration:none; font-size:14px; }
 .bar a.sec { background:rgba(255,255,255,.18); }
 .page { max-width:800px; margin:20px auto; background:#fff; padding:56px 64px; box-shadow:0 4px 24px rgba(0,0,0,.15); line-height:1.55; font-size:14.5px; }
 .entete { text-align:center; border-bottom:3px double #0d2461; padding-bottom:14px; margin-bottom:22px; }
 .entete .sup { font-family:Arial,sans-serif; font-size:22px; font-weight:800; color:#0d2461; letter-spacing:1px; }
 .entete .sup span { color:#2db34a; } .entete small { display:block; font-family:Arial,sans-serif; color:#555; }
 h1 { text-align:center; font-size:19px; margin:18px 0 4px; text-transform:uppercase; } .ref { text-align:center; color:#555; margin-bottom:22px; font-size:13px; }
 h2 { font-size:15px; margin:18px 0 4px; color:#0d2461; }
 .cadre { background:#f4f7fc; border-left:4px solid #1a3a8f; padding:8px 12px; margin:8px 0; }
 table.sign { width:100%; margin-top:30px; border-collapse:collapse; page-break-inside:avoid; } table.sign td { width:50%; vertical-align:top; padding:8px 10px; height:140px; border:1px solid #c8d4f0; }
 .esign .imgs { display:flex; gap:10px; align-items:center; min-height:60px; } .esign img { max-height:70px; max-width:140px; }
 .esign .cur { font-family:'Brush Script MT','Segoe Script','Snell Roundhand',cursive; font-size:28px; color:#0d2461; line-height:1.1; }
 .esign small { display:block; color:#065f46; font-family:Arial,sans-serif; font-size:11px; margin-top:4px; }
 .note { margin-top:10px; font-family:Arial,sans-serif; font-size:12px; color:#555; }
 @media print { body { background:#fff; } .bar { display:none; } .page { box-shadow:none; margin:0; padding:0; max-width:none; } @page { size:A4; margin:20mm; } }
</style></head><body>
<div class="bar"><button onclick="window.print()">🖨️ Imprimer / Enregistrer en PDF</button><a class="sec" href="<?= $e($retour) ?>">← Retour</a><span style="opacity:.8;font-size:13px;">Astuce : dans la fenêtre d'impression, choisissez « Enregistrer au format PDF » ou votre imprimante.</span></div>
<div class="page">
 <div class="entete"><div class="sup">Sup<span>Num</span></div><small>Institut Supérieur du Numérique</small></div>
 <h1>Convention de stage</h1>
 <div class="ref">Référence <?= $e(cs_ref((int)$c['id'])) ?> — établie le <?= $e($d($c['date_creation'])) ?></div>

 <p><strong>Entre :</strong></p>
 <p><strong>SupNum — Institut Supérieur du Numérique</strong>, représenté par <strong><?= $e($c['signataire_supnum']) ?></strong>, ci-après « SUPNUM »,</p>
 <p><strong>Et :</strong></p>
 <p><strong><?= $e($c['nom_entreprise']) ?></strong><?php if (!empty($c['ent_adresse'])): ?>, <?= $e($c['ent_adresse']) ?><?php endif; ?>, représentée par <strong><?= $e($c['ent_responsable'] ?: $c['tuteur_nom']) ?></strong>, ci-après « l'Entreprise »,</p>
 <p><strong>Et :</strong></p>
 <p><strong><?= $e($etu) ?></strong>, étudiant(e) à SUPNUM, matricule <strong><?= $e($c['matricule']) ?></strong>, filière <?= $e($c['filiere']) ?>, niveau <?= $e($c['niveau']) ?>, ci-après « l'Étudiant »,</p>
 <p>Il a été convenu ce qui suit :</p>

 <h2>Article 1 — Objet</h2>
 <p>La présente convention règle les rapports entre SUPNUM, l'Entreprise et l'Étudiant pour la réalisation d'un stage de type <strong><?= $e($type) ?></strong>, partie intégrante du cursus de l'Étudiant.</p>

 <h2>Article 2 — Sujet et missions</h2>
 <div class="cadre"><?= $c['sujet'] ? nl2br($e($c['sujet'])) : 'Les missions sont définies d\'un commun accord entre l\'Entreprise, l\'Étudiant et l\'encadrant pédagogique.' ?></div>

 <h2>Article 3 — Durée</h2>
 <p>Le stage se déroule du <strong><?= $e($d($c['date_debut'])) ?></strong> au <strong><?= $e($d($c['date_fin'])) ?></strong>.</p>

 <h2>Article 4 — Encadrement</h2>
 <p>L'Étudiant est encadré, dans l'Entreprise, par <strong><?= $e($c['tuteur_nom'] ?: $c['ent_responsable']) ?></strong> (tuteur)<?php if (!empty($c['tuteur_email'])): ?> — <?= $e($c['tuteur_email']) ?><?php endif; ?><?php if (!empty($c['tuteur_tel'])): ?> — <?= $e($c['tuteur_tel']) ?><?php endif; ?>.
 <?php if ($ens !== ''): ?>Il est suivi, côté SUPNUM, par son encadrant pédagogique : <strong><?= $e($ens) ?></strong>.<?php endif; ?></p>

 <h2>Article 5 — Gratification</h2>
 <p><?= $e($gratTxt) ?></p>

 <h2>Article 6 — Obligations de l'Étudiant</h2>
 <p>L'Étudiant s'engage à respecter les horaires et le règlement intérieur de l'Entreprise, à faire preuve d'assiduité et de discrétion, à informer son encadrant pédagogique de toute difficulté et à justifier toute absence.</p>

 <h2>Article 7 — Obligations de l'Entreprise</h2>
 <p>L'Entreprise s'engage à accueillir l'Étudiant dans de bonnes conditions, à lui confier des missions en lien avec sa formation, à désigner un tuteur disponible et à respecter les règles d'hygiène et de sécurité.</p>

 <h2>Article 8 — Confidentialité</h2>
 <p>L'Étudiant s'engage à ne divulguer aucune information confidentielle de l'Entreprise, pendant et après le stage. Le rapport de stage est remis à SUPNUM ; l'Entreprise peut demander que certaines informations n'y figurent pas.</p>

 <h2>Article 9 — Assurance et responsabilité</h2>
 <p>L'Étudiant veille à être couvert par une assurance couvrant sa responsabilité civile pendant la durée du stage. L'Entreprise assure les risques liés à son activité et à l'accueil du stagiaire.</p>

 <h2>Article 10 — Rapport et évaluation</h2>
 <p>À la fin du stage, l'Étudiant remet un rapport de stage. Le tuteur évalue le travail de l'Étudiant ; l'encadrant pédagogique et SUPNUM déterminent la note du stage.</p>

 <h2>Article 11 — Interruption du stage</h2>
 <p>En cas de manquement grave, ou de commun accord, le stage peut être interrompu. SUPNUM en est informé sans délai par écrit.</p>

 <p style="margin-top:22px;">Fait en quatre exemplaires, le ____ / ____ / ________.</p>
 <table class="sign">
  <tr>
   <td><strong>Pour SUPNUM</strong><br><?= $e($c['signataire_supnum']) ?>
     <?php if ($sigA): ?><div class="esign"><div class="imgs"><?php if ($imgS): ?><img src="<?= $imgS ?>" alt="Signature"><?php else: ?><span class="cur"><?= $e($c['sig_admin_par']) ?></span><?php endif; ?><?php if ($imgT): ?><img src="<?= $imgT ?>" alt="Tampon"><?php endif; ?></div>
       <small>Signé électroniquement par <?= $e($c['sig_admin_par']) ?><br>le <?= $e(date('d/m/Y \à H:i', strtotime($c['sig_admin_date']))) ?></small></div>
     <?php else: ?><br><br><small>(signature et cachet)</small><?php endif; ?></td>
   <td><strong>Pour l'Entreprise</strong><br><?= $e($c['ent_responsable'] ?: $c['tuteur_nom']) ?> — <?= $e($c['nom_entreprise']) ?>
     <?php if ($sigE): $eS = conv_img_data($c['sig_ent_img'] ?? null); $eT = conv_img_data($c['sig_ent_tampon'] ?? null); ?><div class="esign"><div class="imgs"><?php if ($eS): ?><img src="<?= $eS ?>" alt="Signature"><?php else: ?><span class="cur"><?= $e($c['sig_ent_par']) ?></span><?php endif; ?><?php if ($eT): ?><img src="<?= $eT ?>" alt="Tampon"><?php endif; ?></div>
       <small>Signé électroniquement par <?= $e($c['sig_ent_par']) ?><br>le <?= $e(date('d/m/Y \à H:i', strtotime($c['sig_ent_date']))) ?></small></div>
     <?php else: ?><br><br><small>(signature et cachet)</small><?php endif; ?></td>
  </tr><tr>
   <td colspan="2"><strong>L'Étudiant</strong> — <?= $e($etu) ?>
     <?php if (!empty($c['sig_etu_date'])): $uS = conv_img_data($c['sig_etu_img'] ?? null); ?><div class="esign"><div class="imgs"><?php if ($uS): ?><img src="<?= $uS ?>" alt="Signature"><?php else: ?><span class="cur"><?= $e($c['sig_etu_par']) ?></span><?php endif; ?></div>
       <small>Signé électroniquement par <?= $e($c['sig_etu_par']) ?><br>le <?= $e(date('d/m/Y \à H:i', strtotime($c['sig_etu_date']))) ?></small></div>
     <?php else: ?><br><br><small>(signature manuscrite, précédée de « Lu et approuvé »)</small><?php endif; ?></td>
  </tr>
 </table>
 <p class="note">Les signatures de SUPNUM et de l'Entreprise sont électroniques (horodatées). L'Étudiant signe soit électroniquement, soit à la main après impression.</p>
</div><?php if ($auto): ?><script>window.addEventListener('load', function(){ setTimeout(function(){ window.print(); }, 400); });</script><?php endif; ?></body></html>
<?php
    return ob_get_clean();
}
