<?php
/** Rapport de stage déposé par l'ÉTUDIANT (fichier PDF / Word / Excel). Sans notes : les notes viennent du jury. */
const RS_EXT = ['pdf', 'doc', 'docx', 'xls', 'xlsx'];
const RS_MAX = 10 * 1024 * 1024;

function rs_dossier(): string {
    $d = __DIR__ . '/../uploads/rapports_stage/';
    if (!is_dir($d)) @mkdir($d, 0755, true);
    if (!file_exists($d . '.htaccess')) @file_put_contents($d . '.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
    return $d;
}
function rs_installer(PDO $db): void {
    static $fait = false; if ($fait) return; $fait = true;
    try {
        $ex = $db->query("SHOW COLUMNS FROM rapports_stage")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['nom_original' => 'VARCHAR(255) DEFAULT NULL', 'taille' => 'INT DEFAULT NULL'] as $n => $def)
            if (!in_array($n, $ex, true)) $db->exec("ALTER TABLE rapports_stage ADD COLUMN $n $def");
    } catch (Exception $e) { /* silencieux */ }
}
function rs_taille(int $o): string { return $o >= 1048576 ? round($o / 1048576, 1) . ' Mo' : max(1, round($o / 1024)) . ' Ko'; }

/** Envoie le fichier du rapport (l'appelant a déjà vérifié le droit d'accès). */
function rs_telecharger(array $r): void {
    $p = rs_dossier() . basename((string)($r['fichier'] ?? ''));
    if (empty($r['fichier']) || !is_file($p)) { http_response_code(404); echo "Fichier introuvable."; exit; }
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . str_replace('"', '', $r['nom_original'] ?: basename($p)) . '"');
    header('Content-Length: ' . filesize($p));
    readfile($p); exit;
}

/** Dépôt (ou remplacement) du rapport par l'étudiant. Retourne '' si tout va bien, sinon le message d'erreur. */
function rs_deposer(PDO $db, int $etudiant_id, int $stage_admin_id, array $f, string $commentaire): string {
    if (!$f || ($f['error'] ?? 4) === UPLOAD_ERR_NO_FILE) return "Choisissez d'abord un fichier avec le bouton « Importer le rapport ».";
    if ($f['error'] !== UPLOAD_ERR_OK) return in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? "Le fichier est trop volumineux (maximum 10 Mo)." : "Erreur pendant l'envoi du fichier. Réessayez.";
    $nom = mb_substr(basename($f['name']), 0, 200); $ext = strtolower(pathinfo($nom, PATHINFO_EXTENSION));
    if (!in_array($ext, RS_EXT, true)) return "Format non accepté. Formats autorisés : PDF, Word (.doc, .docx), Excel (.xls, .xlsx).";
    if ($f['size'] > RS_MAX) return "Le fichier est trop volumineux (maximum 10 Mo).";
    $nouveau = 'rs_' . $stage_admin_id . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], rs_dossier() . $nouveau)) return "Impossible d'enregistrer le fichier sur le serveur.";
    $q = $db->prepare("SELECT id, fichier FROM rapports_stage WHERE stage_admin_id = ? AND etudiant_id = ?"); $q->execute([$stage_admin_id, $etudiant_id]); $ancien = $q->fetch();
    $commentaire = mb_substr($commentaire, 0, 500);
    if ($ancien) {
        if (!empty($ancien['fichier'])) @unlink(rs_dossier() . basename($ancien['fichier']));
        $db->prepare("UPDATE rapports_stage SET fichier = ?, nom_original = ?, taille = ?, commentaire = ?, date_depot = NOW(), statut = 'en_attente' WHERE id = ?")->execute([$nouveau, $nom, (int)$f['size'], $commentaire, $ancien['id']]);
    } else {
        $db->prepare("INSERT INTO rapports_stage (etudiant_id, stage_admin_id, fichier, nom_original, taille, commentaire, statut, date_depot) VALUES (?, ?, ?, ?, ?, ?, 'en_attente', NOW())")->execute([$etudiant_id, $stage_admin_id, $nouveau, $nom, (int)$f['size'], $commentaire]);
    }
    return '';
}
