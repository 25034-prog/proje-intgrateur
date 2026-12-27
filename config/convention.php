<?php
/**
 * Conventions de partenariat : génération à partir d'un modèle, suivi de signature
 * (en attente → envoyée → signée → archivée), archivage des documents signés.
 */
const CONV_DELAI_RAPPEL = 15;               // jours après l'envoi avant alerte « non signée »
const CONV_TAILLE_MAX = 10 * 1024 * 1024;   // 10 Mo

function conv_installer(PDO $db): void {
    static $fait = false; if ($fait) return; $fait = true;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS conventions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            projet_partenariat_id INT NOT NULL,
            statut ENUM('en_attente','envoyee','signee','archivee') NOT NULL DEFAULT 'en_attente',
            duree_semestres TINYINT NOT NULL DEFAULT 1,
            referent_nom VARCHAR(150) NOT NULL,
            referent_email VARCHAR(150) DEFAULT NULL,
            referent_tel VARCHAR(40) DEFAULT NULL,
            signataire_supnum VARCHAR(150) NOT NULL,
            stages TINYINT(1) NOT NULL DEFAULT 1,
            date_creation DATETIME DEFAULT CURRENT_TIMESTAMP,
            date_envoi DATETIME DEFAULT NULL,
            date_signature DATETIME DEFAULT NULL,
            date_archivage DATETIME DEFAULT NULL,
            fichier_signe VARCHAR(120) DEFAULT NULL,
            nom_original VARCHAR(200) DEFAULT NULL,
            taille INT DEFAULT NULL,
            rappel_envoye TINYINT(1) NOT NULL DEFAULT 0,
            UNIQUE KEY uq_projet (projet_partenariat_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e) { /* silencieux */ }
    // Colonnes de signature électronique (ajoutées si absentes)
    $cols = ['sig_admin_par' => 'VARCHAR(150) DEFAULT NULL', 'sig_admin_date' => 'DATETIME DEFAULT NULL', 'sig_admin_ip' => 'VARCHAR(45) DEFAULT NULL',
             'sig_admin_img' => 'VARCHAR(80) DEFAULT NULL', 'sig_admin_tampon' => 'VARCHAR(80) DEFAULT NULL',
             'sig_part_par' => 'VARCHAR(150) DEFAULT NULL', 'sig_part_date' => 'DATETIME DEFAULT NULL', 'sig_part_ip' => 'VARCHAR(45) DEFAULT NULL',
             'sig_part_img' => 'VARCHAR(80) DEFAULT NULL', 'sig_part_tampon' => 'VARCHAR(80) DEFAULT NULL'];
    try {
        $ex = $db->query("SHOW COLUMNS FROM conventions")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($cols as $n => $def) if (!in_array($n, $ex, true)) $db->exec("ALTER TABLE conventions ADD COLUMN $n $def");
    } catch (Exception $e) { /* silencieux */ }
}

function conv_statuts(): array {
    return ['en_attente' => ['En attente', 'badge-warning'], 'envoyee' => ['Envoyée', 'badge-info'],
            'signee' => ['Signée', 'badge-success'], 'archivee' => ['Archivée', 'badge-purple']];
}
function conv_ref(int $id): string { return 'CONV-' . date('Y') . '-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT); }

/** Nombre de jours de retard de signature (0 si pas en retard). */
function conv_retard(array $c): int {
    if ($c['statut'] !== 'envoyee' || empty($c['date_envoi'])) return 0;
    $j = (int)floor((time() - strtotime($c['date_envoi'])) / 86400);
    return $j >= CONV_DELAI_RAPPEL ? $j : 0;
}

function conv_get(PDO $db, int $id): ?array {
    $st = $db->prepare("SELECT c.*, p.titre, p.description, p.domaine, p.organisation, p.utilisateur_id AS org_uid,
                               u.nom AS u_nom, u.prenom AS u_prenom, u.email AS u_email
                        FROM conventions c JOIN projets_partenariat p ON p.id = c.projet_partenariat_id
                        LEFT JOIN utilisateurs u ON u.id = p.utilisateur_id WHERE c.id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function conv_notifier_admins(PDO $db, string $titre, string $msg, string $lien = 'conventions.php'): void {
    foreach ($db->query("SELECT id FROM utilisateurs WHERE role = 'administrateur'")->fetchAll(PDO::FETCH_COLUMN) as $aid) {
        $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu, lien) VALUES (?, 'general', ?, ?, 0, ?)")->execute([$aid, $titre, $msg, $lien]);
    }
}

/** Alerte (une seule fois) aux administrateurs pour les conventions envoyées mais non signées depuis trop longtemps. */
function conv_rappels(PDO $db): void {
    try {
        $q = $db->prepare("SELECT c.id, p.organisation, p.titre FROM conventions c JOIN projets_partenariat p ON p.id = c.projet_partenariat_id
                           WHERE c.statut = 'envoyee' AND c.rappel_envoye = 0 AND c.date_envoi < (NOW() - INTERVAL " . CONV_DELAI_RAPPEL . " DAY)");
        $q->execute();
        foreach ($q->fetchAll() as $r) {
            conv_notifier_admins($db, 'Convention non signée', "La convention « " . $r['titre'] . " » (" . $r['organisation'] . ") est envoyée depuis plus de " . CONV_DELAI_RAPPEL . " jours sans signature.");
            $db->prepare("UPDATE conventions SET rappel_envoye = 1 WHERE id = ?")->execute([$r['id']]);
        }
    } catch (Exception $e) { /* silencieux */ }
}

function conv_dossier(): string {
    $d = __DIR__ . '/../uploads/conventions/';
    if (!is_dir($d)) @mkdir($d, 0755, true);
    if (!file_exists($d . '.htaccess')) @file_put_contents($d . '.htaccess', "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
    return $d;
}

/** Enregistre le scan signé ; retourne '' si OK, sinon le message d'erreur. */
function conv_enregistrer_signe(PDO $db, int $conv_id, array $f): string {
    $c = conv_get($db, $conv_id);
    if (!$c) return "Convention introuvable.";
    if ($c['statut'] === 'archivee') return "Cette convention est archivée : elle ne peut plus être modifiée.";
    if (empty($f['name']) || ($f['error'] ?? 4) !== UPLOAD_ERR_OK) return "Choisissez le document signé (PDF, JPG ou PNG).";
    if ($f['size'] > CONV_TAILLE_MAX) return "Fichier trop lourd (10 Mo maximum).";
    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['pdf', 'jpg', 'jpeg', 'png'], true)) return "Format refusé : PDF, JPG ou PNG uniquement.";
    $nom = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], conv_dossier() . $nom)) return "Échec de l'enregistrement du fichier.";
    if (!empty($c['fichier_signe'])) @unlink(conv_dossier() . basename($c['fichier_signe']));
    $db->prepare("UPDATE conventions SET statut = 'signee', fichier_signe = ?, nom_original = ?, taille = ?, date_signature = NOW() WHERE id = ?")
       ->execute([$nom, basename($f['name']), (int)$f['size'], $conv_id]);
    return '';
}

function conv_telecharger(array $c): void {
    $chemin = conv_dossier() . basename((string)$c['fichier_signe']);
    if (empty($c['fichier_signe']) || !is_file($chemin)) { http_response_code(404); exit('Fichier introuvable.'); }
    $ext = strtolower(pathinfo($chemin, PATHINFO_EXTENSION));
    $types = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];
    header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
    header('Content-Disposition: attachment; filename="' . conv_ref((int)$c['id']) . '-signee.' . $ext . '"');
    header('Content-Length: ' . filesize($chemin));
    readfile($chemin);
    exit;
}

/* ---------- Signature électronique ---------- */
function conv_img_data(?string $f): string {
    if (!$f) return '';
    $p = conv_dossier() . basename($f);
    if (!is_file($p)) return '';
    $mime = strtolower(pathinfo($p, PATHINFO_EXTENSION)) === 'png' ? 'image/png' : 'image/jpeg';
    return 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($p));
}
/** Image enregistrée une seule fois par l'admin : 'signature' ou 'tampon' (nom de fichier ou null). */
function conv_reglage_img(string $type): ?string {
    foreach (['png', 'jpg', 'jpeg'] as $x) { $n = $type . '_supnum.' . $x; if (is_file(conv_dossier() . $n)) return $n; }
    return null;
}
function conv_supprimer_reglage(string $type): void {
    foreach (['png', 'jpg', 'jpeg'] as $x) @unlink(conv_dossier() . $type . '_supnum.' . $x);
}
function conv_sauver_reglage(string $type, array $f): string {
    if (!in_array($type, ['signature', 'tampon'], true)) return "Type d'image invalide.";
    if (empty($f['name']) || ($f['error'] ?? 4) !== UPLOAD_ERR_OK) return "Choisissez une image (PNG ou JPG).";
    if ($f['size'] > 2 * 1024 * 1024) return "Image trop lourde (2 Mo maximum).";
    $info = @getimagesize($f['tmp_name']);
    if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) return "Format refusé : PNG ou JPG uniquement.";
    $ext = $info[2] === IMAGETYPE_PNG ? 'png' : 'jpg';
    conv_supprimer_reglage($type);
    return move_uploaded_file($f['tmp_name'], conv_dossier() . $type . '_supnum.' . $ext) ? '' : "Échec de l'enregistrement de l'image.";
}
function conv_envoyer_image(string $type): void {
    $n = conv_reglage_img($type);
    if (!$n) { http_response_code(404); exit; }
    header('Content-Type: ' . (str_ends_with($n, '.png') ? 'image/png' : 'image/jpeg'));
    header('Cache-Control: no-store');
    readfile(conv_dossier() . $n);
    exit;
}

/** L'admin signe électroniquement (signature + tampon figés pour cette convention) puis envoie. */
function conv_signer_admin(PDO $db, array $c, string $nom): string {
    if ($c['statut'] !== 'en_attente') return "Action impossible sur cette convention.";
    $nom = trim($nom);
    if (mb_strlen($nom) < 3) return "Indiquez le nom du signataire SUPNUM.";
    $img = [];
    foreach (['signature', 'tampon'] as $t) {
        $img[$t] = null; $src = conv_reglage_img($t);
        if ($src) { $dst = 'sig' . (int)$c['id'] . '_' . $t . '.' . pathinfo($src, PATHINFO_EXTENSION); if (@copy(conv_dossier() . $src, conv_dossier() . $dst)) $img[$t] = $dst; }
    }
    $db->prepare("UPDATE conventions SET statut = 'envoyee', date_envoi = NOW(), rappel_envoye = 0, sig_admin_par = ?, sig_admin_date = NOW(), sig_admin_ip = ?, sig_admin_img = ?, sig_admin_tampon = ? WHERE id = ?")
       ->execute([mb_substr($nom, 0, 150), $_SERVER['REMOTE_ADDR'] ?? null, $img['signature'], $img['tampon'], (int)$c['id']]);
    if ($c['org_uid']) $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu, lien) VALUES (?, 'general', ?, ?, 0, 'conventions.php')")
        ->execute([$c['org_uid'], 'Convention à signer', "La convention du projet « " . $c['titre'] . " » est signée par SUPNUM. Ouvrez la rubrique Conventions pour la lire et la signer."]);
    return '';
}

/** Le partenaire signe électroniquement (uniquement si SUPNUM a déjà signé). */
/** Image facultative de signature / tampon déposée par le signataire (PNG ou JPG, 2 Mo). Retourne [nom_de_fichier|null, erreur]. */
function conv_img_signataire(array $f, string $prefix): array {
    if (empty($f['name']) || ($f['error'] ?? 4) === UPLOAD_ERR_NO_FILE) return [null, ''];
    if (($f['error'] ?? 4) !== UPLOAD_ERR_OK) return [null, "Échec du dépôt de l'image."];
    if ($f['size'] > 2 * 1024 * 1024) return [null, "Image trop lourde (2 Mo maximum)."];
    $info = @getimagesize($f['tmp_name']);
    if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) return [null, "Format refusé : PNG ou JPG uniquement."];
    $nom = $prefix . '.' . ($info[2] === IMAGETYPE_PNG ? 'png' : 'jpg');
    foreach (['png', 'jpg'] as $x) @unlink(conv_dossier() . $prefix . '.' . $x);
    return move_uploaded_file($f['tmp_name'], conv_dossier() . $nom) ? [$nom, ''] : [null, "Échec de l'enregistrement de l'image."];
}

function conv_signer_part(PDO $db, array $c, string $nom, bool $accepte, array $files = []): string {
    if ($c['statut'] !== 'envoyee') return "Cette convention ne peut plus être signée.";
    if (empty($c['sig_admin_date'])) return "SUPNUM n'a pas signé électroniquement : déposez plutôt le scan du document signé.";
    if (!$accepte) return "Cochez la case pour confirmer que vous avez lu et accepté la convention.";
    $nom = trim($nom);
    if (mb_strlen($nom) < 3) return "Tapez votre nom complet pour signer.";
    $img = [];
    foreach (['signature', 'tampon'] as $t) {
        [$fn, $err] = conv_img_signataire($files[$t] ?? [], 'p' . (int)$c['id'] . '_' . $t);
        if ($err) return ucfirst($t) . ' : ' . $err;
        if (!$fn && isset($_SESSION['user_id'])) { require_once __DIR__ . '/signature_perso.php'; $fn = sp_copier((int)$_SESSION['user_id'], 'partenariat', $t, 'p' . (int)$c['id'] . '_' . $t); }
        $img[$t] = $fn;
    }
    $db->prepare("UPDATE conventions SET statut = 'signee', date_signature = NOW(), sig_part_par = ?, sig_part_date = NOW(), sig_part_ip = ?, sig_part_img = ?, sig_part_tampon = ? WHERE id = ?")
       ->execute([mb_substr($nom, 0, 150), $_SERVER['REMOTE_ADDR'] ?? null, $img['signature'], $img['tampon'], (int)$c['id']]);
    conv_notifier_admins($db, 'Convention signée', "L'organisation « " . $c['organisation'] . " » a signé électroniquement la convention du projet « " . $c['titre'] . " ».");
    return '';
}

/** Document de la convention (HTML imprimable A4 → « Enregistrer en PDF »). */
function conv_document_html(array $c, string $retour, bool $auto = false): string {
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $duree = (int)$c['duree_semestres'] === 2 ? '2 semestres (une année universitaire)' : '1 semestre';
    $date = date('d/m/Y', strtotime($c['date_creation']));
    $stages = $c['stages']
        ? "À l'issue du projet, l'Organisation pourra proposer des stages ou accueillir en stage tout ou partie des étudiants de l'équipe, dans le cadre d'une convention de stage distincte."
        : "Aucune offre de stage n'est prévue à ce stade ; toute proposition ultérieure fera l'objet d'une convention de stage distincte.";
    ob_start(); ?>
<!DOCTYPE html>
<html lang="fr"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e(conv_ref((int)$c['id'])) ?> — Convention de partenariat</title>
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
 table.sign { width:100%; margin-top:40px; border-collapse:collapse; } table.sign td { width:50%; vertical-align:top; padding:6px 10px; height:120px; }
 .esign { margin-top:6px; } .esign .imgs { display:flex; gap:10px; align-items:center; min-height:60px; }
 .esign img { max-height:70px; max-width:150px; } .esign .cur { font-family:'Brush Script MT','Segoe Script','Snell Roundhand',cursive; font-size:30px; color:#0d2461; line-height:1.1; }
 .esign small { display:block; color:#065f46; font-family:Arial,sans-serif; font-size:11px; margin-top:4px; }
 .certif { margin-top:18px; border:1px solid #a7f3d0; background:#ecfdf5; color:#065f46; padding:8px 12px; font-family:Arial,sans-serif; font-size:12px; border-radius:6px; }
 .proj { background:#f4f7fc; border-left:4px solid #1a3a8f; padding:8px 12px; margin:8px 0; }
 @media print { body { background:#fff; } .bar { display:none; } .page { box-shadow:none; margin:0; padding:0; max-width:none; } @page { size:A4; margin:20mm; } }
</style></head><body>
<div class="bar"><button onclick="window.print()">🖨️ Imprimer / Enregistrer en PDF</button><a class="sec" href="<?= $e($retour) ?>">← Retour</a><span style="opacity:.8;font-size:13px;">Astuce : dans la fenêtre d'impression, choisissez « Enregistrer au format PDF ».</span></div>
<div class="page">
 <div class="entete"><div class="sup">Sup<span>Num</span></div><small>Institut Supérieur du Numérique</small></div>
 <h1>Convention de partenariat pédagogique</h1>
 <div class="ref">Référence <?= $e(conv_ref((int)$c['id'])) ?> — établie le <?= $e($date) ?></div>

 <p><strong>Entre :</strong></p>
 <p><strong>SupNum — Institut Supérieur du Numérique</strong>, représenté par <strong><?= $e($c['signataire_supnum']) ?></strong>, ci-après « SUPNUM »,</p>
 <p><strong>Et :</strong></p>
 <p><strong><?= $e($c['organisation']) ?></strong>, représentée par <strong><?= $e($c['referent_nom']) ?></strong>, ci-après « l'Organisation »,</p>
 <p>Il a été convenu ce qui suit :</p>

 <h2>Article 1 — Objet</h2>
 <p>La présente convention encadre la réalisation, par une équipe d'étudiants de SUPNUM, du projet suivant proposé par l'Organisation :</p>
 <div class="proj"><strong><?= $e($c['titre']) ?></strong><?php if (!empty($c['domaine'])): ?> — <?= $e($c['domaine']) ?><?php endif; ?><?php if (!empty($c['description'])): ?><br><small><?= nl2br($e(mb_strimwidth($c['description'], 0, 600, '…'))) ?></small><?php endif; ?></div>

 <h2>Article 2 — Visée pédagogique</h2>
 <p>Le projet poursuit une finalité exclusivement pédagogique : il permet aux étudiants d'appliquer leurs compétences à un besoin réel, sous la supervision d'un tuteur enseignant de SUPNUM. Il est évalué par un jury et donne lieu à une note et à des crédits.</p>

 <h2>Article 3 — Gratuité</h2>
 <p>Le projet est réalisé à titre gratuit. Aucune rémunération, indemnité ou contrepartie financière n'est due par l'Organisation à SUPNUM ni aux étudiants.</p>

 <h2>Article 4 — Obligation de moyens</h2>
 <p>SUPNUM et l'équipe d'étudiants s'engagent à mettre en œuvre les moyens raisonnables pour mener le projet à bien. Il s'agit d'une obligation de moyens et non de résultat : le calendrier académique prime et la livraison d'une solution opérationnelle n'est pas garantie.</p>

 <h2>Article 5 — Référent de l'Organisation</h2>
 <p>L'Organisation désigne comme référent : <strong><?= $e($c['referent_nom']) ?></strong><?php if ($c['referent_email']): ?> — <?= $e($c['referent_email']) ?><?php endif; ?><?php if ($c['referent_tel']): ?> — <?= $e($c['referent_tel']) ?><?php endif; ?>. Il est l'interlocuteur de l'équipe et du tuteur : il précise le besoin, fournit les données et participe aux réunions de suivi.</p>

 <h2>Article 6 — Durée</h2>
 <p>Le projet est conduit sur <strong><?= $e($duree) ?></strong>, à compter de la signature de la présente convention.</p>

 <h2>Article 7 — Données et confidentialité</h2>
 <p>Les données mises à disposition par l'Organisation sont utilisées uniquement pour les besoins du projet. SUPNUM et les étudiants s'engagent à en respecter la confidentialité et à ne pas les diffuser sans accord écrit de l'Organisation.</p>

 <h2>Article 8 — Stages et prolongements</h2>
 <p><?= $e($stages) ?></p>

 <?php
   $sigA = !empty($c['sig_admin_date']); $sigP = !empty($c['sig_part_date']);
   $dtA = $sigA ? date('d/m/Y \à H:i', strtotime($c['sig_admin_date'])) : '';
   $dtP = $sigP ? date('d/m/Y \à H:i', strtotime($c['sig_part_date'])) : '';
   $imgS = $sigA ? conv_img_data($c['sig_admin_img'] ?? null) : ''; $imgT = $sigA ? conv_img_data($c['sig_admin_tampon'] ?? null) : '';
 ?>
 <p style="margin-top:22px;">Fait en deux exemplaires<?php if ($sigP): ?>, le <?= $e(date('d/m/Y', strtotime($c['sig_part_date']))) ?>.<?php else: ?>, le ____ / ____ / ________.<?php endif; ?></p>
 <table class="sign"><tr>
   <td><strong>Pour SUPNUM</strong><br><?= $e($c['signataire_supnum']) ?>
     <?php if ($sigA): ?><div class="esign"><div class="imgs"><?php if ($imgS): ?><img src="<?= $imgS ?>" alt="Signature"><?php else: ?><span class="cur"><?= $e($c['sig_admin_par']) ?></span><?php endif; ?><?php if ($imgT): ?><img src="<?= $imgT ?>" alt="Tampon"><?php endif; ?></div>
       <small>Signé électroniquement par <?= $e($c['sig_admin_par']) ?><br>le <?= $e($dtA) ?></small></div>
     <?php else: ?><br><br><small>(signature et cachet)</small><?php endif; ?></td>
   <td><strong>Pour l'Organisation</strong><br><?= $e($c['referent_nom']) ?> — <?= $e($c['organisation']) ?>
     <?php if ($sigP): $pS = conv_img_data($c['sig_part_img'] ?? null); $pT = conv_img_data($c['sig_part_tampon'] ?? null); ?><div class="esign"><div class="imgs"><?php if ($pS): ?><img src="<?= $pS ?>" alt="Signature"><?php else: ?><span class="cur"><?= $e($c['sig_part_par']) ?></span><?php endif; ?><?php if ($pT): ?><img src="<?= $pT ?>" alt="Tampon"><?php endif; ?></div>
       <small>Signé électroniquement par <?= $e($c['sig_part_par']) ?><br>le <?= $e($dtP) ?></small></div>
     <?php else: ?><br><br><small>(signature et cachet)</small><?php endif; ?></td>
 </tr></table>
 <?php if ($sigA && $sigP): ?><div class="certif">✔ Convention signée électroniquement par les deux parties — référence <?= $e(conv_ref((int)$c['id'])) ?> — signatures horodatées ci-dessus.</div><?php endif; ?>
</div><?php if ($auto): ?><script>window.addEventListener('load', function(){ setTimeout(function(){ window.print(); }, 400); });</script><?php endif; ?></body></html>
<?php
    return ob_get_clean();
}
