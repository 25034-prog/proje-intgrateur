<?php
/**
 * Signature et tampon PERSONNELS (enregistrés une fois, utilisés à chaque signature électronique).
 *  - administrateur : les images communes de SUPNUM (déjà utilisées par les conventions) ;
 *  - entreprise, partenariat : signature + tampon ;
 *  - étudiant : signature seulement.
 */
require_once __DIR__ . '/convention.php';

function sp_types(string $role): array { return $role === 'etudiant' ? ['signature'] : ['signature', 'tampon']; }

function sp_get(int $uid, string $role, string $type): ?string {
    if ($role === 'administrateur') return conv_reglage_img($type);
    foreach (['png', 'jpg'] as $x) { $n = 'u' . $uid . '_' . $type . '.' . $x; if (is_file(conv_dossier() . $n)) return $n; }
    return null;
}
function sp_supprimer(int $uid, string $role, string $type): void {
    if ($role === 'administrateur') { conv_supprimer_reglage($type); return; }
    foreach (['png', 'jpg'] as $x) @unlink(conv_dossier() . 'u' . $uid . '_' . $type . '.' . $x);
}
function sp_sauver(int $uid, string $role, string $type, array $f): string {
    if (!in_array($type, sp_types($role), true)) return "Type d'image invalide.";
    if ($role === 'administrateur') return conv_sauver_reglage($type, $f);
    if (empty($f['name']) || ($f['error'] ?? 4) !== UPLOAD_ERR_OK) return "Choisissez une image (PNG ou JPG).";
    if ($f['size'] > 2 * 1024 * 1024) return "Image trop lourde (2 Mo maximum).";
    $info = @getimagesize($f['tmp_name']);
    if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) return "Format refusé : PNG ou JPG uniquement.";
    sp_supprimer($uid, $role, $type);
    $n = 'u' . $uid . '_' . $type . '.' . ($info[2] === IMAGETYPE_PNG ? 'png' : 'jpg');
    return move_uploaded_file($f['tmp_name'], conv_dossier() . $n) ? '' : "Échec de l'enregistrement de l'image.";
}
/** Nom du signataire enregistré (préremplit les formulaires de signature). */
function sp_nom_get(int $uid, string $role = ''): string {
    $f = conv_dossier() . 'u' . $uid . '_nom.txt';
    return is_file($f) ? trim((string)@file_get_contents($f)) : '';
}
function sp_nom_set(int $uid, string $nom): string {
    $nom = trim(preg_replace('/\s+/', ' ', $nom));
    $f = conv_dossier() . 'u' . $uid . '_nom.txt';
    if ($nom === '') { @unlink($f); return ''; }
    if (mb_strlen($nom) < 3 || mb_strlen($nom) > 150) return "Le nom du signataire doit faire entre 3 et 150 caractères.";
    return @file_put_contents($f, $nom) === false ? "Échec de l'enregistrement du nom." : '';
}

/** Bloc « images » d'un formulaire de signature : n'affiche un champ fichier que pour ce qui n'est pas déjà enregistré. */
function sp_bloc_form(int $uid, string $role): string {
    $manque = []; $ok = [];
    foreach (sp_types($role) as $t) { if (sp_get($uid, $role, $t)) $ok[] = $t; else $manque[] = $t; }
    $h = '';
    if ($ok) {
        $h .= '<div class="cv-meta" style="margin:8px 0;display:flex;gap:12px;align-items:center;flex-wrap:wrap;">';
        foreach ($ok as $t) $h .= '<span style="display:inline-flex;align-items:center;gap:6px;">✔ ' . ($t === 'tampon' ? 'Tampon' : 'Signature') . ' enregistré(e) <img src="signature.php?img=' . $t . '" alt="" style="height:34px;background:#fff;border:1px solid var(--border);border-radius:6px;padding:2px;"></span>';
        $h .= '<a href="signature.php">Modifier</a></div>';
    }
    if ($manque) {
        $h .= '<div class="cv-meta" style="margin:8px 0 4px;">Pas encore enregistré : <a href="signature.php">l\'ajouter une fois pour toutes</a>, ou le choisir ici (facultatif) :</div><div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:8px;">';
        foreach ($manque as $t) $h .= '<label class="cv-meta">' . ($t === 'tampon' ? 'Tampon' : 'Signature') . '<br><input type="file" name="' . $t . '" accept="image/png,image/jpeg"></label>';
        $h .= '</div>';
    }
    return $h;
}

/** Copie l'image enregistrée vers la convention (figée pour ce document). Retourne le nom du fichier ou null. */
function sp_copier(int $uid, string $role, string $type, string $dest_prefix): ?string {
    $src = sp_get($uid, $role, $type); if (!$src) return null;
    $dst = $dest_prefix . '.' . pathinfo($src, PATHINFO_EXTENSION);
    foreach (['png', 'jpg'] as $x) @unlink(conv_dossier() . $dest_prefix . '.' . $x);
    return @copy(conv_dossier() . $src, conv_dossier() . $dst) ? $dst : null;
}

/** Traite les actions de la page (envoi, suppression, aperçu). Retourne [message, erreur]. */
function sp_traiter(int $uid, string $role): array {
    if (isset($_GET['img']) && in_array($_GET['img'], sp_types($role), true)) {
        $n = sp_get($uid, $role, $_GET['img']);
        if (!$n) { http_response_code(404); exit; }
        header('Content-Type: ' . (str_ends_with($n, '.png') ? 'image/png' : 'image/jpeg')); header('Cache-Control: no-store');
        readfile(conv_dossier() . $n); exit;
    }
    $msg = ''; $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $type = $_POST['type'] ?? '';
        if (($_POST['action'] ?? '') === 'nom') { $err = sp_nom_set($uid, (string)($_POST['nom'] ?? '')); if ($err === '') $msg = '✅ Nom du signataire enregistré.'; return [$msg, $err]; }
        if (($_POST['action'] ?? '') === 'supprimer' && in_array($type, sp_types($role), true)) { sp_supprimer($uid, $role, $type); $msg = ($type === 'tampon' ? 'Tampon' : 'Signature') . ' supprimé(e).'; }
        elseif (($_POST['action'] ?? '') === 'enregistrer') {
            $err = sp_sauver($uid, $role, (string)$type, $_FILES['image'] ?? []);
            if ($err === '') $msg = '✅ ' . ($type === 'tampon' ? 'Tampon' : 'Signature') . ' enregistré(e). Il/elle sera utilisé(e) à votre prochaine signature.';
        }
    }
    return [$msg, $err];
}

/** Contenu HTML de la page « Signature et tampon » (commun à tous les rôles). */
function sp_html(int $uid, string $role): string {
    ob_start(); ?>
<style>
.sp-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:18px;}
.sp-prev{border:2px dashed var(--border);border-radius:12px;min-height:130px;display:flex;align-items:center;justify-content:center;background:#fff;margin:10px 0;padding:10px;}
.sp-prev img{max-width:100%;max-height:150px;}
.sp-prev span{color:#5a74b5;font-size:13px;}
.sp-form{display:flex;gap:10px;flex-wrap:wrap;align-items:center;}
</style>
<div class="card" style="border-left:5px solid #2db34a;">
    <p style="margin:0;">Enregistrez votre <?= $role === 'etudiant' ? 'signature' : 'signature et votre tampon' ?> <strong>une seule fois</strong> : ils seront utilisés automatiquement à chaque convention que vous signez électroniquement, sans attendre une nouvelle convention. Images PNG ou JPG (2 Mo maximum) ; un PNG à fond transparent donne le meilleur rendu.</p>
</div>
<div class="card">
    <div class="card-header"><span class="card-title"><i class="fas fa-user-pen"></i> Nom du signataire</span></div>
    <form method="POST" class="sp-form"><input type="hidden" name="action" value="nom">
        <input type="text" name="nom" value="<?= htmlspecialchars(sp_nom_get($uid)) ?>" placeholder="Nom et prénom du signataire" maxlength="150" style="padding:8px 12px;border:1.5px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);min-width:260px;">
        <button class="btn btn-green btn-sm" type="submit"><i class="fas fa-save"></i> Enregistrer</button>
    </form>
    <p style="margin:8px 0 0;font-size:12px;color:var(--text-muted);">Ce nom est prérempli à chaque signature : plus besoin de le retaper.</p>
</div>
<div class="sp-grid">
<?php foreach (sp_types($role) as $t): $has = sp_get($uid, $role, $t) !== null; $lib = $t === 'tampon' ? 'Tampon' : 'Signature'; ?>
    <div class="card">
        <div class="card-header"><span class="card-title"><i class="fas <?= $t === 'tampon' ? 'fa-stamp' : 'fa-signature' ?>"></i> <?= $role === 'administrateur' ? $lib . ' de SUPNUM' : 'Ma ' . strtolower($lib) ?></span>
            <span class="badge <?= $has ? 'badge-success' : 'badge-warning' ?>"><?= $has ? 'Enregistré' : 'Non enregistré' ?></span></div>
        <div class="sp-prev"><?php if ($has): ?><img src="?img=<?= $t ?>&t=<?= time() ?>" alt="<?= $lib ?>"><?php else: ?><span>Aucune image pour le moment</span><?php endif; ?></div>
        <form method="POST" enctype="multipart/form-data" class="sp-form">
            <input type="hidden" name="action" value="enregistrer"><input type="hidden" name="type" value="<?= $t ?>">
            <input type="file" name="image" accept="image/png,image/jpeg" required>
            <button class="btn btn-green btn-sm" type="submit"><i class="fas fa-upload"></i> <?= $has ? 'Remplacer' : 'Enregistrer' ?></button>
        </form>
        <?php if ($has): ?>
        <form method="POST" style="margin-top:8px;"><input type="hidden" name="action" value="supprimer"><input type="hidden" name="type" value="<?= $t ?>">
            <button class="btn btn-danger btn-sm" type="submit" onclick="return confirm('Supprimer cette image ?')"><i class="fas fa-trash"></i> Supprimer</button></form>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
</div>
<?php if ($role === 'etudiant'): ?>
<div class="card"><p style="margin:0;color:var(--text-muted);">Vous pouvez signer votre convention de stage <strong>électroniquement</strong> avec cette signature, ou bien l'imprimer, la signer à la main et déposer le scan : les deux méthodes restent possibles.</p></div>
<?php endif; ?>
<?php return ob_get_clean();
}
