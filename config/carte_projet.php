<?php
// ============================================================
// config/carte_projet.php — Carte d'un projet partenaire
//   Nom de référence (PAM_2026_Malnutrition), point focal, dates de début et de fin, état du projet,
//   documents réunis en un seul endroit, liens, journal des échanges importants.
// Utilisée par : admin/fiche_projet.php, partenariat/projet.php, enseignant/projets_partenaires.php, etudiant/projets_partenariat.php
// ============================================================
require_once __DIR__ . '/devlab.php';
require_once __DIR__ . '/donnees_partenariat.php';
require_once __DIR__ . '/convention.php';

const CP_JOURS_BIENTOT = 30;   // « fin proche » à partir de ce nombre de jours
const CP_RAPPELS = [30, 7];    // rappels envoyés ce nombre de jours avant la fin, puis un rappel si la date est dépassée

function cp_h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function cp_date(?string $d): string { return $d ? date('d/m/Y', strtotime($d)) : '—'; }

function cp_installer(PDO $db): void {
    static $fait = false;
    if ($fait) return;
    $fait = true;
    $cols = $db->query("SHOW COLUMNS FROM projets_partenariat")->fetchAll(PDO::FETCH_COLUMN);
    $ajouts = [
        'reference'        => "VARCHAR(120) NULL",
        'contact_nom'      => "VARCHAR(150) NULL",
        'contact_fonction' => "VARCHAR(150) NULL",
        'contact_email'    => "VARCHAR(150) NULL",
        'contact_tel'      => "VARCHAR(40) NULL",
        'contact_autre'    => "VARCHAR(200) NULL",
        'date_debut'       => "DATE NULL",
        'date_fin'         => "DATE NULL",
        'rappel_fin'       => "VARCHAR(10) NULL",
    ];
    foreach ($ajouts as $nom => $def) if (!in_array($nom, $cols, true)) $db->exec("ALTER TABLE projets_partenariat ADD COLUMN $nom $def");
    $db->exec("CREATE TABLE IF NOT EXISTS liens_partenariat (
        id INT AUTO_INCREMENT PRIMARY KEY,
        projet_id INT NOT NULL,
        titre VARCHAR(150) NOT NULL,
        url VARCHAR(500) NOT NULL,
        ajoute_par INT NOT NULL,
        date_ajout DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_projet (projet_id)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS journal_partenariat (
        id INT AUTO_INCREMENT PRIMARY KEY,
        projet_id INT NOT NULL,
        date_echange DATE NOT NULL,
        type VARCHAR(20) NOT NULL,
        resume TEXT NOT NULL,
        participants VARCHAR(250) NULL,
        auteur_id INT NULL,
        auteur_nom VARCHAR(150) NOT NULL,
        date_saisie DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_projet (projet_id, date_echange)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    cp_completer_references($db);
}

// ---------------------------------------------------------------- nom de référence : Partenaire_Année_Titre
/** Texte sans accents ni ponctuation, mots séparés par des espaces. */
function cp_mots(string $s): array {
    $s = strtr($s, ['à'=>'a','â'=>'a','ä'=>'a','á'=>'a','ã'=>'a','ç'=>'c','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','í'=>'i','î'=>'i','ï'=>'i','ñ'=>'n','ó'=>'o','ô'=>'o','ö'=>'o','ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','œ'=>'oe',
                    'À'=>'A','Â'=>'A','Ä'=>'A','Á'=>'A','Ç'=>'C','É'=>'E','È'=>'E','Ê'=>'E','Ë'=>'E','Í'=>'I','Î'=>'I','Ï'=>'I','Ó'=>'O','Ô'=>'O','Ö'=>'O','Ú'=>'U','Ù'=>'U','Û'=>'U','Ü'=>'U','Œ'=>'OE']);
    $petits = ['de','du','des','d','la','le','les','l','et','en','a','au','aux','un','une','pour','par','sur','dans','avec','contre','of','the','and','for'];
    $mots = preg_split('/[^\p{L}\p{N}]+/u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return array_values(array_filter($mots, fn($m) => !in_array(mb_strtolower($m), $petits, true)));
}

/** Sigle du partenaire : « Programme alimentaire mondial (PAM) » ou « Programme alimentaire mondial » donnent PAM. */
function cp_sigle(string $organisation): string {
    if (preg_match('/\(\s*(\p{Lu}[\p{Lu}\p{N}]{1,9})\s*\)/u', $organisation, $m)) return $m[1];
    $mots = cp_mots($organisation);
    foreach ($mots as $m) if (preg_match('/^\p{Lu}[\p{Lu}\p{N}]{1,9}$/u', $m)) return $m;   // un sigle est déjà écrit
    if (count($mots) >= 2) return mb_strtoupper(implode('', array_map(fn($m) => mb_substr($m, 0, 1), array_slice($mots, 0, 6))));
    return $mots ? mb_convert_case($mots[0], MB_CASE_TITLE, 'UTF-8') : 'Partenaire';
}

/** Référence proposée. Le titre est réduit à ses 3 premiers mots importants. */
function cp_reference_auto(array $p): string {
    $org = trim((string)($p['organisation'] ?? '')) ?: trim(($p['u_prenom'] ?? '') . ' ' . ($p['u_nom'] ?? ''));
    $titre = implode('_', array_map(fn($m) => mb_strtoupper(mb_substr($m, 0, 1)) . mb_substr($m, 1), array_slice(cp_mots($p['titre']), 0, 3)));
    return mb_substr(cp_sigle($org) . '_' . date('Y', strtotime($p['date_proposition'] ?: 'now')) . '_' . ($titre ?: 'Projet'), 0, 110);
}

/** Référence libre : ajoute _2, _3… si un autre projet la porte déjà. */
function cp_reference_libre(PDO $db, string $ref, int $projet_id): string {
    $st = $db->prepare("SELECT 1 FROM projets_partenariat WHERE reference = ? AND id <> ?");
    for ($n = 1, $essai = $ref; ; $essai = $ref . '_' . ++$n) {
        $st->execute([$essai, $projet_id]);
        if (!$st->fetchColumn()) return $essai;
    }
}

/** Donne une référence aux projets qui n'en ont pas encore (anciens projets et nouvelles propositions). */
function cp_completer_references(PDO $db): void {
    $maj = $db->prepare("UPDATE projets_partenariat SET reference = ? WHERE id = ?");
    foreach ($db->query("SELECT p.id, p.titre, p.organisation, p.date_proposition, u.nom AS u_nom, u.prenom AS u_prenom FROM projets_partenariat p
                         LEFT JOIN utilisateurs u ON u.id = p.utilisateur_id WHERE p.reference IS NULL ORDER BY p.id")->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $maj->execute([cp_reference_libre($db, cp_reference_auto($p), (int)$p['id']), $p['id']]);
    }
}

// ---------------------------------------------------------------- lecture et droits
function cp_projet(PDO $db, int $id): ?array {
    $st = $db->prepare("SELECT p.*, u.nom AS u_nom, u.prenom AS u_prenom, u.email AS u_email, u.telephone AS u_tel
                        FROM projets_partenariat p JOIN utilisateurs u ON u.id = p.utilisateur_id WHERE p.id = ?");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** 'admin' | 'partenaire' | 'encadrant' | 'membre' | '' (aucun droit sur ce projet). */
function cp_role(PDO $db, array $p, int $uid, string $role): string {
    if ($role === 'administrateur') return 'admin';
    if ($role === 'partenariat') return (int)$p['utilisateur_id'] === $uid ? 'partenaire' : '';
    if ($role === 'enseignant') {
        $st = $db->prepare("SELECT 1 FROM groupes_partenariat g JOIN enseignants en ON en.id = g.enseignant_id WHERE g.projet_id = ? AND en.utilisateur_id = ? LIMIT 1");
        $st->execute([$p['id'], $uid]);
        return $st->fetchColumn() ? 'encadrant' : '';
    }
    if ($role === 'etudiant') {
        $st = $db->prepare("SELECT 1 FROM groupes_partenariat g JOIN groupes_partenariat_membres m ON m.groupe_id = g.id JOIN etudiants e ON e.id = m.etudiant_id WHERE g.projet_id = ? AND e.utilisateur_id = ? LIMIT 1");
        $st->execute([$p['id'], $uid]);
        return $st->fetchColumn() ? 'membre' : '';
    }
    return '';
}

/** Personnes du projet à prévenir : [utilisateur => page]. */
function cp_participants(PDO $db, array $p, bool $etudiants = true): array {
    $d = [(int)$p['utilisateur_id'] => 'projet.php?id=' . (int)$p['id']];
    foreach ($db->query("SELECT id FROM utilisateurs WHERE role = 'administrateur'")->fetchAll(PDO::FETCH_COLUMN) as $a) $d[(int)$a] = 'fiche_projet.php?id=' . (int)$p['id'];
    $st = $db->prepare("SELECT DISTINCT en.utilisateur_id FROM groupes_partenariat g JOIN enseignants en ON en.id = g.enseignant_id WHERE g.projet_id = ?");
    $st->execute([$p['id']]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) $d[(int)$u] = 'projets_partenaires.php';
    if ($etudiants) {
        $st = $db->prepare("SELECT DISTINCT e.utilisateur_id FROM groupes_partenariat g JOIN groupes_partenariat_membres m ON m.groupe_id = g.id JOIN etudiants e ON e.id = m.etudiant_id WHERE g.projet_id = ?");
        $st->execute([$p['id']]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) $d[(int)$u] = 'projets_partenariat.php';
    }
    return $d;
}

// ---------------------------------------------------------------- dates et état du projet
/** Jours avant la fin (négatif si la date est dépassée), null sans date de fin. */
function cp_jours_restants(array $p): ?int {
    return empty($p['date_fin']) ? null : (int)round((strtotime($p['date_fin']) - strtotime(date('Y-m-d'))) / 86400);
}

/** Vérifie deux dates (AAAA-MM-JJ). Retourne le message d'erreur ou ''. */
function cp_verifier_dates(string $debut, string $fin): string {
    foreach ([$debut, $fin] as $d) {
        $x = DateTime::createFromFormat('Y-m-d', $d);
        if (!$x || $x->format('Y-m-d') !== $d) return "Indiquez la date de début et la date de fin du projet.";
    }
    return $fin > $debut ? '' : "La date de fin doit être après la date de début.";
}

function cp_situations(): array {
    return [
        'critique'  => ['Critique', 'badge-danger'],
        'attention' => ['À surveiller', 'badge-warning'],
        'normale'   => ['Normal', 'badge-success'],
        'attente'   => ['Pas encore démarré', 'badge-info'],
        'termine'   => ['Terminé', 'badge-purple'],
        'refuse'    => ['Non retenu', 'badge-info'],
    ];
}

/**
 * Situation d'un projet : ['code', 'raisons' => [], 'taux' => avancement moyen].
 * $etats : suivi_etat() des équipes non clôturées ; $sans_encadrant : nombre d'équipes sans encadrant.
 * Critique : date de fin dépassée, équipe bloquée, ou moins de 30 jours restants avec moins de 50 % d'avancement.
 */
function cp_situation(array $p, string $etape, array $etats, int $sans_encadrant): array {
    $taux = $etats ? (int)round(array_sum(array_column($etats, 'taux')) / count($etats)) : 0;
    if ($etape === 'termine') return ['code' => 'termine', 'raisons' => [], 'taux' => 100];
    if ($etape !== 'en_cours') return ['code' => $etape === 'refuse' ? 'refuse' : 'attente', 'raisons' => [], 'taux' => 0];
    $critique = []; $attention = [];
    $j = cp_jours_restants($p);
    if ($j !== null && $j < 0) $critique[] = 'Date de fin dépassée de ' . -$j . ' jour' . ($j < -1 ? 's' : '');
    elseif ($j !== null && $j <= CP_JOURS_BIENTOT && $etats) {
        if ($taux < 50) $critique[] = "Il reste $j jour" . ($j > 1 ? 's' : '') . " et l'avancement est de $taux %";
        else $attention[] = "Fin du projet dans $j jour" . ($j > 1 ? 's' : '');
    }
    foreach ($etats as $e) {
        if ($e['statut'] === 'bloque') $critique[] = 'Une équipe est bloquée';
        elseif ($e['statut'] === 'en_retard') $attention = array_merge($attention, $e['raisons'] ?: ['Une équipe est en retard']);
    }
    if ($sans_encadrant) $attention[] = $sans_encadrant > 1 ? "$sans_encadrant équipes sans encadrant" : 'Équipe sans encadrant';
    if ($j === null) $attention[] = 'Date de fin non fixée';
    if (!$etats) $attention[] = "Aucune équipe formée";
    return ['code' => $critique ? 'critique' : ($attention ? 'attention' : 'normale'), 'raisons' => array_values(array_unique(array_merge($critique, $attention))), 'taux' => $taux];
}
function cp_badge_situation(array $s): string {
    [$lib, $cls] = cp_situations()[$s['code']];
    return '<span class="badge ' . $cls . '"' . ($s['raisons'] ? ' title="' . cp_h(implode(' · ', $s['raisons'])) . '"' : '') . '>' . $lib . '</span>';
}

/** Rappels de fin de projet : 30 jours avant, 7 jours avant, puis quand la date est dépassée. */
function cp_rappels(PDO $db): void {
    cp_installer($db);
    $maj = $db->prepare("UPDATE projets_partenariat SET rappel_fin = ? WHERE id = ?");
    foreach (dl_projets($db) as $p) {
        $j = cp_jours_restants($p);
        if ($p['etape'] !== 'en_cours' || $j === null || $j > max(CP_RAPPELS)) continue;
        $palier = 'J0';
        if ($j >= 0) foreach (CP_RAPPELS as $r) if ($j <= $r) $palier = 'J' . $r;
        if ($p['rappel_fin'] === $palier) continue;
        $maj->execute([$palier, $p['id']]);
        suivi_notifier($db, cp_participants($db, $p), 'Échéance du projet ' . $p['reference'],
            $j < 0 ? 'La date de fin du projet « ' . $p['titre'] . ' » (' . cp_date($p['date_fin']) . ') est dépassée et le projet n\'est pas clôturé.'
                   : 'Le projet « ' . $p['titre'] . ' » se termine le ' . cp_date($p['date_fin']) . ($j ? " (dans $j jour" . ($j > 1 ? 's' : '') . ')' : " (aujourd'hui)") . '.');
    }
}

// ---------------------------------------------------------------- journal des échanges importants
function cp_types_echange(): array {
    return ['reunion' => 'Réunion', 'appel' => 'Appel', 'email' => 'E-mail', 'decision' => 'Décision', 'visite' => 'Visite', 'autre' => 'Autre', 'systeme' => 'Enregistrement automatique'];
}
/** Ajoute une ligne au journal. Le nom de l'auteur est copié : il reste lisible même si le compte est supprimé. */
function cp_journal(PDO $db, int $projet_id, string $resume, string $type = 'systeme', ?string $date = null, string $participants = ''): void {
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $st = $db->prepare("SELECT TRIM(CONCAT(COALESCE(u.prenom,''), ' ', COALESCE(u.nom,''), COALESCE((SELECT CONCAT(' (', e.matricule, ')') FROM etudiants e WHERE e.utilisateur_id = u.id LIMIT 1), ''))) FROM utilisateurs u WHERE u.id = ?");
    $st->execute([$uid]);
    $db->prepare("INSERT INTO journal_partenariat (projet_id, date_echange, type, resume, participants, auteur_id, auteur_nom) VALUES (?, ?, ?, ?, ?, ?, ?)")
       ->execute([$projet_id, $date ?: date('Y-m-d'), $type, $resume, $participants !== '' ? mb_substr($participants, 0, 250) : null, $uid ?: null, $st->fetchColumn() ?: 'Plateforme']);
}

/** Supprime un projet et tout ce qui lui est rattaché. */
function cp_supprimer_projet(PDO $db, int $id): void {
    foreach (dp_fichiers($db, $id) as $f) dp_supprimer($db, (int)$f['id'], 0, true);
    $db->prepare("DELETE FROM groupes_partenariat_membres WHERE groupe_id IN (SELECT id FROM groupes_partenariat WHERE projet_id = ?)")->execute([$id]);
    foreach (['donnees_partenariat_notifs', 'groupes_partenariat', 'interets_partenariat', 'destinataires_partenariat', 'liens_partenariat', 'journal_partenariat'] as $t)
        $db->prepare("DELETE FROM $t WHERE projet_id = ?")->execute([$id]);
    $db->prepare("DELETE FROM projets_partenariat WHERE id = ?")->execute([$id]);
}

// ---------------------------------------------------------------- formulaires (POST)
/** Coordonnées du point focal envoyées par un formulaire : [valeurs, erreur]. */
function cp_lire_contact(array $post): array {
    $c = [];
    foreach (['nom' => 150, 'fonction' => 150, 'email' => 150, 'tel' => 40, 'autre' => 200] as $k => $max) $c["contact_$k"] = mb_substr(trim((string)($post["contact_$k"] ?? '')), 0, $max);
    if ($c['contact_nom'] === '') return [$c, "Indiquez le nom du point focal."];
    if (!filter_var($c['contact_email'], FILTER_VALIDATE_EMAIL)) return [$c, "Indiquez une adresse e-mail valide pour le point focal."];
    return [$c, ''];
}

/** Traite les actions de la carte puis recharge la page. $retour : adresse de la carte. */
function cp_controleur(PDO $db, ?array $p, int $uid, string $role, string $retour): void {
    $act = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['cp_action'] ?? '') : '';
    if ($act === '' || !$p) return;
    $qui = cp_role($db, $p, $uid, $role);
    $id = (int)$p['id'];
    $ok = ''; $err = '';
    if ($qui === '' || $qui === 'membre') $err = "Action non autorisée.";
    elseif ($act === 'contact' && $qui !== 'encadrant') {
        [$c, $err] = cp_lire_contact($_POST);
        if ($err === '') {
            $db->prepare("UPDATE projets_partenariat SET contact_nom = ?, contact_fonction = ?, contact_email = ?, contact_tel = ?, contact_autre = ? WHERE id = ?")
               ->execute([...array_values(array_map(fn($v) => $v !== '' ? $v : null, $c)), $id]);
            if ((string)$p['contact_nom'] !== '' && $p['contact_nom'] !== $c['contact_nom']) cp_journal($db, $id, 'Nouveau point focal : ' . $c['contact_nom'] . ' (avant : ' . $p['contact_nom'] . ').');
            $ok = "✅ Point focal enregistré.";
        }
    } elseif ($act === 'reference' && $qui === 'admin') {
        $ref = preg_replace('/_+/', '_', preg_replace('/[^\p{L}\p{N}_-]+/u', '_', trim((string)($_POST['reference'] ?? ''))));
        $ref = trim(mb_substr($ref, 0, 110), '_');
        if ($ref === '') $err = "Le nom du projet ne peut pas être vide.";
        elseif ($ref !== cp_reference_libre($db, $ref, $id)) $err = "Un autre projet porte déjà ce nom.";
        else { $db->prepare("UPDATE projets_partenariat SET reference = ? WHERE id = ?")->execute([$ref, $id]); $ok = "✅ Nom du projet enregistré."; }
    } elseif ($act === 'dates' && $qui === 'admin') {
        [$ok, $err] = cp_changer_dates($db, $p, (string)($_POST['date_debut'] ?? ''), (string)($_POST['date_fin'] ?? ''), trim((string)($_POST['motif'] ?? '')));
    } elseif ($act === 'fichiers' && $qui !== 'encadrant') {
        if (empty($_FILES['fichiers']['name'][0])) $err = "Choisissez au moins un fichier.";
        else {
            [$nb, $errs] = dp_deposer($db, $id, $uid, $_FILES['fichiers']);
            if ($nb) $ok = "✅ $nb fichier(s) déposé(s).";
            $err = implode(' ', $errs);
        }
    } elseif ($act === 'suppr_fichier' && $qui !== 'encadrant') {
        $st = $db->prepare("SELECT 1 FROM donnees_partenariat WHERE id = ? AND projet_id = ?");
        $st->execute([(int)($_POST['id'] ?? 0), $id]);
        if ($st->fetchColumn() && dp_supprimer($db, (int)$_POST['id'], $uid, $qui === 'admin')) $ok = "Fichier supprimé."; else $err = "Fichier introuvable.";
    } elseif ($act === 'lien') {
        $titre = mb_substr(trim((string)($_POST['titre'] ?? '')), 0, 150);
        $url = trim((string)($_POST['url'] ?? ''));
        if ($titre === '') $err = "Donnez un nom au lien.";
        elseif (!preg_match('~^https?://~i', $url) || !filter_var($url, FILTER_VALIDATE_URL) || strlen($url) > 500) $err = "L'adresse doit commencer par http:// ou https://.";
        else { $db->prepare("INSERT INTO liens_partenariat (projet_id, titre, url, ajoute_par) VALUES (?, ?, ?, ?)")->execute([$id, $titre, $url, $uid]); $ok = "✅ Lien ajouté."; }
    } elseif ($act === 'suppr_lien') {
        $st = $db->prepare("DELETE FROM liens_partenariat WHERE id = ? AND projet_id = ?" . ($qui === 'admin' ? '' : ' AND ajoute_par = ' . $uid));
        $st->execute([(int)($_POST['id'] ?? 0), $id]);
        if ($st->rowCount()) $ok = "Lien supprimé."; else $err = "Vous ne pouvez supprimer que vos propres liens.";
    } elseif ($act === 'journal') {
        $type = (string)($_POST['type'] ?? ''); $resume = trim((string)($_POST['resume'] ?? '')); $date = (string)($_POST['date_echange'] ?? '');
        $x = DateTime::createFromFormat('Y-m-d', $date);
        if ($type === 'systeme' || !isset(cp_types_echange()[$type])) $err = "Choisissez le type d'échange.";
        elseif (!$x || $x->format('Y-m-d') !== $date || $date > date('Y-m-d')) $err = "Indiquez la date de l'échange (pas dans le futur).";
        elseif ($resume === '') $err = "Écrivez le résumé de l'échange.";
        else { cp_journal($db, $id, $resume, $type, $date, trim((string)($_POST['participants'] ?? ''))); $ok = "✅ Échange ajouté au journal."; }
    } else $err = "Action non autorisée.";
    $_SESSION['cp_flash'] = [$ok, $err];
    header('Location: ' . $retour);
    exit;
}
function cp_flash(): array { $f = $_SESSION['cp_flash'] ?? ['', '']; unset($_SESSION['cp_flash']); return $f; }

/** Fixe ou change les dates. Reporter une fin déjà fixée demande un motif, gardé dans le journal ; tout le monde est prévenu. Retourne [ok, erreur]. */
function cp_changer_dates(PDO $db, array $p, string $debut, string $fin, string $motif = ''): array {
    if ($err = cp_verifier_dates($debut, $fin)) return ['', $err];
    if ($debut === $p['date_debut'] && $fin === $p['date_fin']) return ['Les dates sont inchangées.', ''];
    $change = !empty($p['date_fin']) && $fin !== $p['date_fin'];
    if ($change && $motif === '') return ['', "La date de fin est déjà fixée : indiquez le motif du changement."];
    $db->prepare("UPDATE projets_partenariat SET date_debut = ?, date_fin = ?, rappel_fin = NULL WHERE id = ?")->execute([$debut, $fin, $p['id']]);
    $txt = $change ? 'Date de fin changée : ' . cp_date($p['date_fin']) . ' → ' . cp_date($fin) . '. Motif : ' . $motif
                   : 'Dates du projet : du ' . cp_date($debut) . ' au ' . cp_date($fin) . '.';
    cp_journal($db, (int)$p['id'], $txt);
    suivi_notifier($db, cp_participants($db, $p), 'Dates du projet ' . $p['reference'], $txt, (int)($_SESSION['user_id'] ?? 0));
    return ['✅ Dates enregistrées.', ''];
}

// ---------------------------------------------------------------- affichage
function cp_css(): string {
    return '<style>
.cp-tete{border-left:5px solid var(--green-main)}.cp-tete.critique{border-left-color:#ef4444}.cp-tete.attention{border-left-color:#f59e0b}
.cp-ref{font-size:22px;font-weight:800;color:var(--text);overflow-wrap:anywhere}.cp-titre{font-size:14px;color:var(--text-muted);margin:2px 0 10px}
.cp-badges{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.cp-faits{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin-top:14px}
.cp-faits>div{background:var(--bg);border-radius:10px;padding:10px 14px}.cp-faits small{display:block;color:var(--text-muted);font-size:12px}.cp-faits b{font-size:17px}
.cp-faits span{white-space:nowrap}.cp-retard{color:#b91c1c}.cp-bientot{color:#b45309}
.cp-barre{height:8px;border-radius:99px;background:var(--border);overflow:hidden;margin-top:8px}.cp-barre span{display:block;height:100%;background:var(--green-main)}
.cp-raisons{margin:12px 0 0 18px;font-size:13px}
.cp-kv{display:grid;grid-template-columns:130px 1fr;gap:6px 12px;font-size:13px}.cp-kv dt{color:var(--text-muted);font-weight:600}.cp-kv dd{margin:0;overflow-wrap:anywhere}
.cp-grille{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:18px}.cp-grille>.card{margin-bottom:0}.cp-grille{margin-bottom:18px}
.cp-form{display:grid;gap:10px;margin-top:10px;padding:12px;border:1px dashed var(--border);border-radius:10px;background:var(--bg)}
.cp-form label{font-size:12px;font-weight:600;color:var(--text-sec)}.cp-ligne{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px}
.cp-form input,.cp-form select,.cp-form textarea{width:100%;margin-top:4px;padding:8px 10px;border:1.5px solid var(--border);border-radius:8px;background:var(--surface);color:var(--text);font-family:inherit;font-size:13px}
.cp-plus{margin-top:10px}.cp-plus>summary{cursor:pointer;font-size:13px;font-weight:600;color:var(--blue-main)}
.cp-table td{padding:8px 12px;font-size:13px}.cp-table form{display:inline}
.cp-lien{color:var(--blue-main);font-weight:600;overflow-wrap:anywhere}
.cp-journal{list-style:none;margin:0;padding:0}.cp-journal li{border-left:3px solid var(--border);padding:2px 0 14px 14px;font-size:13px}
.cp-journal small{color:var(--text-muted)}.cp-journal p{margin-top:4px;overflow-wrap:anywhere}
.cp-vide{font-size:13px;color:var(--text-muted)}.badge-purple{background:#ede9fe;color:#5b21b6}
[data-theme="dark"] .cp-lien,[data-theme="dark"] .cp-plus>summary{color:var(--text-sec)}
@media print{.cp-plus,.cp-form{display:none}}
</style>';
}

/** Date de fin en clair : « 30/06/2026 — reste 45 jours ». */
function cp_fin_html(array $p, bool $en_cours = true): string {
    $j = cp_jours_restants($p);
    if ($j === null) return '<b class="' . ($en_cours ? 'cp-bientot' : '') . '">À fixer</b>';
    $o = '<b>' . cp_date($p['date_fin']) . '</b>';
    if (!$en_cours) return $o;
    if ($j < 0) return $o . ' <span class="cp-retard">dépassée de ' . -$j . ' j</span>';
    return $o . ' <span class="' . ($j <= CP_JOURS_BIENTOT ? 'cp-bientot' : '') . '">' . ($j ? "reste $j j" : "aujourd'hui") . '</span>';
}

/** En-tête : nom, état, dates, avancement. $p vient de dl_projet(). */
function cp_entete(array $p, bool $admin = false): string {
    [$el, $ec] = dl_etapes()[$p['etape']];
    $s = $p['situation'];
    $o = '<div class="card cp-tete ' . $s['code'] . '"><div class="cp-ref">' . cp_h($p['reference']) . '</div><div class="cp-titre">' . cp_h($p['titre']) . '</div>'
       . '<div class="cp-badges"><span class="badge ' . $ec . '">' . cp_h($el) . '</span>' . ($p['etape'] === 'en_cours' ? cp_badge_situation($s) : '')
       . '<span class="badge badge-info">' . cp_h($p['domaine_classe']) . '</span>'
       . (sel_resume($p) ? '<span class="badge badge-info">' . cp_h(sel_resume($p)) . '</span>' : '') . '</div>'
       . '<div class="cp-faits"><div><small>Début</small><b>' . ($p['date_debut'] ? cp_date($p['date_debut']) : 'À fixer') . '</b></div>'
       . '<div><small>Fin</small>' . cp_fin_html($p, $p['etape'] === 'en_cours') . '</div>'
       . '<div><small>Avancement</small><b>' . $s['taux'] . ' %</b><div class="cp-barre"><span style="width:' . $s['taux'] . '%"></span></div></div>'
       . '<div><small>Étudiants</small><b>' . $p['nb_etudiants'] . '</b></div></div>';
    if ($s['raisons']) $o .= '<ul class="cp-raisons"><li>' . implode('</li><li>', array_map('cp_h', $s['raisons'])) . '</li></ul>';
    if ($admin) {
        $o .= '<details class="cp-plus"' . ($p['etape'] === 'en_cours' && !$p['date_fin'] ? ' open' : '') . '><summary>Modifier les dates</summary><form method="POST" class="cp-form"><input type="hidden" name="cp_action" value="dates"><div class="cp-ligne">'
            . '<label>Début *<input type="date" name="date_debut" required value="' . cp_h($p['date_debut']) . '"></label><label>Fin *<input type="date" name="date_fin" required value="' . cp_h($p['date_fin']) . '"></label></div>'
            . ($p['date_fin'] ? '<label>Motif, si la date de fin change <input type="text" name="motif" maxlength="300" placeholder="Il sera gardé dans le journal et envoyé aux participants"></label>' : '')
            . '<div><button class="btn btn-green btn-sm" type="submit">Enregistrer les dates</button></div></form></details>'
            . '<details class="cp-plus"><summary>Modifier le nom du projet</summary><form method="POST" class="cp-form"><input type="hidden" name="cp_action" value="reference">'
            . '<label>Partenaire_Année_Titre<input type="text" name="reference" required maxlength="110" value="' . cp_h($p['reference']) . '"></label>'
            . '<div><button class="btn btn-green btn-sm" type="submit">Enregistrer le nom</button></div></form></details>';
    }
    return $o . '</div>';
}

/** Champs du point focal (formulaire de proposition du partenaire et carte du projet). */
function cp_champs_contact(array $v): string {
    $c = fn($k, $lib, $type, $plus = '') => '<label>' . $lib . '<input type="' . $type . '" name="contact_' . $k . '" value="' . cp_h($v["contact_$k"] ?? '') . '" ' . $plus . '></label>';
    return '<div class="cp-ligne">' . $c('nom', 'Nom *', 'text', 'required maxlength="150"') . $c('fonction', 'Fonction', 'text', 'maxlength="150"') . '</div>'
         . '<div class="cp-ligne">' . $c('email', 'E-mail *', 'email', 'required maxlength="150"') . $c('tel', 'Téléphone', 'tel', 'maxlength="40"') . '</div>'
         . $c('autre', 'Autre moyen de contact', 'text', 'maxlength="200" placeholder="WhatsApp, Teams…"');
}

/** Partenaire et point focal. */
function cp_bloc_contact(array $p, bool $modifier): string {
    $org = $p['organisation'] ?: trim($p['u_prenom'] . ' ' . $p['u_nom']);
    $o = '<div class="card"><div class="card-header"><span class="card-title">Partenaire et point focal</span></div><dl class="cp-kv"><dt>Partenaire</dt><dd><b>' . cp_h($org) . '</b></dd>';
    if ($p['contact_nom']) {
        $o .= '<dt>Point focal</dt><dd><b>' . cp_h($p['contact_nom']) . '</b>' . ($p['contact_fonction'] ? '<br>' . cp_h($p['contact_fonction']) : '') . '</dd>'
            . '<dt>E-mail</dt><dd><a class="cp-lien" href="mailto:' . cp_h($p['contact_email']) . '">' . cp_h($p['contact_email']) . '</a></dd>'
            . '<dt>Téléphone</dt><dd>' . cp_h($p['contact_tel'] ?: '—') . '</dd>'
            . ($p['contact_autre'] ? '<dt>Autre contact</dt><dd>' . cp_h($p['contact_autre']) . '</dd>' : '');
    } else {
        $o .= '<dt>Point focal</dt><dd><span class="badge badge-warning">non renseigné</span></dd>';
    }
    $o .= '<dt>Compte</dt><dd>' . cp_h(trim($p['u_prenom'] . ' ' . $p['u_nom'])) . ' · ' . cp_h($p['u_email']) . '</dd></dl>';
    if ($modifier) {
        $defaut = $p['contact_nom'] ? $p : ['contact_nom' => trim($p['u_prenom'] . ' ' . $p['u_nom']), 'contact_email' => $p['u_email'], 'contact_tel' => $p['u_tel']];
        $o .= '<details class="cp-plus"><summary>' . ($p['contact_nom'] ? 'Modifier' : 'Ajouter') . ' le point focal</summary><form method="POST" class="cp-form"><input type="hidden" name="cp_action" value="contact">'
            . cp_champs_contact($defaut) . '<div><button class="btn btn-green btn-sm" type="submit">Enregistrer</button></div></form></details>';
    }
    return $o . '</div>';
}

/** Encadrant et étudiants de chaque équipe. $groupes : ep_groupes_projet(). */
function cp_bloc_equipes(array $p, array $groupes, string $lien_gestion = ''): string {
    $o = '<div class="card"><div class="card-header"><span class="card-title">Encadrant et étudiants</span>' . ($lien_gestion ? '<a class="btn btn-primary btn-sm" href="' . cp_h($lien_gestion) . '">Invitations et équipe</a>' : '') . '</div>';
    if (!$groupes) $o .= '<p class="cp-vide">Aucune équipe formée pour le moment.</p>';
    foreach ($groupes as $i => $g) {
        $o .= ($i ? '<hr style="border:0;border-top:1px solid var(--border);margin:12px 0;">' : '') . '<dl class="cp-kv"><dt>Équipe</dt><dd><b>' . cp_h($g['nom']) . '</b> ' . ep_badge_taille(count($g['membres']), (int)$p['nb_requis']) . '</dd>'
            . '<dt>Encadrant</dt><dd>' . ($g['enseignant_id'] ? '<b>' . cp_h(trim($g['enc_prenom'] . ' ' . $g['enc_nom'])) . '</b><br>' . cp_h($g['enc_email']) : '<span class="badge badge-danger">aucun</span>') . '</dd>'
            . '<dt>Étudiants</dt><dd>' . (implode('<br>', array_map(fn($m) => cp_h($m['prenom'] . ' ' . $m['nom']) . ' — ' . cp_h($m['matricule']) . ' · ' . cp_h(nu_libelle($m['niveau'])), $g['membres'])) ?: '—') . '</dd></dl>';
    }
    return $o . '</div>';
}

function cp_liens(PDO $db, int $projet_id): array {
    $st = $db->prepare("SELECT l.*, TRIM(CONCAT(COALESCE(u.prenom,''), ' ', COALESCE(u.nom,''), COALESCE((SELECT CONCAT(' (', e.matricule, ')') FROM etudiants e WHERE e.utilisateur_id = u.id LIMIT 1), ''))) AS auteur FROM liens_partenariat l LEFT JOIN utilisateurs u ON u.id = l.ajoute_par WHERE l.projet_id = ? ORDER BY l.date_ajout DESC");
    $st->execute([$projet_id]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Nature d'un fichier déposé, d'après son extension. */
function cp_nature(string $nom): string {
    $x = strtolower(pathinfo($nom, PATHINFO_EXTENSION));
    if (in_array($x, ['png', 'jpg', 'jpeg'], true)) return 'Image';
    if (in_array($x, ['pdf', 'doc', 'docx', 'txt'], true)) return 'Document';
    return 'Données';
}

/** Tout ce qui est rattaché au projet : convention, fichiers et liens du partenaire, livrables des équipes. $qui : cp_role(). */
function cp_bloc_documents(PDO $db, array $p, array $groupes, string $qui, int $uid): string {
    $id = (int)$p['id'];
    $st = $db->prepare("SELECT * FROM conventions WHERE projet_partenariat_id = ?");
    $st->execute([$id]);
    $conv = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    $ouvert = $qui !== 'membre' || dp_disponible($p);   // les étudiants attendent la date d'accès aux données
    $lignes = [];   // [nature, contenu HTML, auteur, date, bouton]
    $suppr = fn($action, $fid) => '<form method="POST" onsubmit="return confirm(\'Supprimer ?\')"><input type="hidden" name="cp_action" value="' . $action . '"><input type="hidden" name="id" value="' . (int)$fid . '"><button class="btn btn-danger btn-sm" type="submit">Supprimer</button></form>';
    if ($conv) {
        [$lib, $cls] = conv_statuts()[$conv['statut']];
        $voir = in_array($qui, ['admin', 'partenaire'], true) && ($qui === 'admin' || $conv['statut'] !== 'en_attente');
        $lignes[] = ['Convention', ($voir ? '<a class="cp-lien" target="_blank" href="convention_doc.php?id=' . (int)$conv['id'] . '">Convention de partenariat</a>' : 'Convention de partenariat') . ' <span class="badge ' . $cls . '">' . cp_h($lib) . '</span>', 'SupNum', $conv['date_creation'], ''];
        if ($conv['fichier_signe'] && $voir) $lignes[] = ['Convention', '<a class="cp-lien" href="conventions.php?telecharger=' . (int)$conv['id'] . '">Convention signée</a>', '', $conv['date_signature'], ''];
    }
    $noms = $db->prepare("SELECT d.*, TRIM(CONCAT(COALESCE(u.prenom,''), ' ', COALESCE(u.nom,''), COALESCE((SELECT CONCAT(' (', e.matricule, ')') FROM etudiants e WHERE e.utilisateur_id = u.id LIMIT 1), ''))) AS auteur FROM donnees_partenariat d LEFT JOIN utilisateurs u ON u.id = d.depose_par WHERE d.projet_id = ? ORDER BY d.date_depot DESC");
    $noms->execute([$id]);
    foreach ($noms->fetchAll(PDO::FETCH_ASSOC) as $f) {
        $nom = cp_h($f['nom_original']);
        $lignes[] = [cp_nature($f['nom_original']), ($ouvert ? '<a class="cp-lien" href="../donnees_partenariat.php?id=' . (int)$f['id'] . '">' . $nom . '</a>' : $nom) . ' <small>' . dp_taille_txt((int)$f['taille']) . '</small>', $f['auteur'], $f['date_depot'],
                     in_array($qui, ['admin', 'partenaire'], true) ? $suppr('suppr_fichier', $f['id']) : ''];
    }
    foreach (cp_liens($db, $id) as $l) {
        $lignes[] = ['Lien', $ouvert ? '<a class="cp-lien" href="' . cp_h($l['url']) . '" target="_blank" rel="noopener noreferrer">' . cp_h($l['titre']) . '</a>' : cp_h($l['titre']), $l['auteur'], $l['date_ajout'],
                     $qui === 'admin' || ($qui !== 'membre' && (int)$l['ajoute_par'] === $uid) ? $suppr('suppr_lien', $l['id']) : ''];
    }
    if ($groupes) {
        $ids = implode(',', array_map(fn($g) => (int)$g['id'], $groupes));
        foreach ($db->query("SELECT l.*, TRIM(CONCAT(COALESCE(u.prenom,''), ' ', COALESCE(u.nom,''), COALESCE((SELECT CONCAT(' (', e.matricule, ')') FROM etudiants e WHERE e.utilisateur_id = u.id LIMIT 1), ''))) AS auteur
                             FROM suivi_livrables l LEFT JOIN utilisateurs u ON u.id = l.depose_par WHERE l.type_equipe = 'partenaire' AND l.equipe_id IN ($ids) ORDER BY l.date_depot DESC")->fetchAll(PDO::FETCH_ASSOC) as $l)
            $lignes[] = ['Livrable', '<a class="cp-lien" href="../suivi_fichier.php?id=' . (int)$l['id'] . '">' . cp_h($l['titre']) . '</a> <small>' . cp_h($l['nom_original']) . '</small>', $l['auteur'], $l['date_depot'], ''];
    }
    $o = '<div class="card"><div class="card-header"><span class="card-title">Documents du projet</span><span class="badge badge-info">' . count($lignes) . '</span></div>'
       . '<p class="cp-vide" style="margin-bottom:10px;">Convention, fichiers et liens du partenaire, livrables de l\'équipe. Visibles seulement par l\'administration, le partenaire, l\'encadrant et l\'équipe'
       . (dp_disponible($p) ? '.' : ' ; l\'équipe voit les fichiers et les liens à partir du ' . cp_date($p['date_acces_donnees']) . '.') . '</p>';
    if ($lignes) {
        $o .= '<div class="table-wrap"><table class="cp-table"><thead><tr><th>Type</th><th>Document</th><th>Ajouté par</th><th>Date</th><th></th></tr></thead><tbody>';
        foreach ($lignes as [$nature, $contenu, $auteur, $date, $bouton]) $o .= '<tr><td>' . $nature . '</td><td>' . $contenu . '</td><td>' . cp_h($auteur ?: '—') . '</td><td>' . cp_date($date) . '</td><td>' . $bouton . '</td></tr>';
        $o .= '</tbody></table></div>';
    } else $o .= '<p class="cp-vide">Aucun document pour le moment.</p>';
    if (in_array($qui, ['admin', 'partenaire'], true)) {
        $o .= '<details class="cp-plus"><summary>Déposer des fichiers</summary><form method="POST" enctype="multipart/form-data" class="cp-form"><input type="hidden" name="cp_action" value="fichiers">'
            . '<label>Données, images, rapports (' . dp_taille_txt(dp_taille_max()) . ' maximum par fichier)<input type="file" name="fichiers[]" multiple required accept=".' . implode(',.', dp_extensions()) . '"></label>'
            . '<div><button class="btn btn-green btn-sm" type="submit">Déposer</button></div></form></details>';
    }
    if ($qui !== 'membre') {
        $o .= '<details class="cp-plus"><summary>Ajouter un lien</summary><form method="POST" class="cp-form"><input type="hidden" name="cp_action" value="lien"><div class="cp-ligne"><label>Nom *<input type="text" name="titre" required maxlength="150" placeholder="Ex : Dossier partagé"></label>'
            . '<label>Adresse *<input type="url" name="url" required maxlength="500" placeholder="https://"></label></div><div><button class="btn btn-green btn-sm" type="submit">Ajouter</button></div></form></details>';
    }
    return $o . '</div>';
}

/** Journal des échanges importants : on ajoute, on ne modifie pas et on ne supprime pas. */
function cp_bloc_journal(PDO $db, array $p, bool $ajouter): string {
    $st = $db->prepare("SELECT * FROM journal_partenariat WHERE projet_id = ? ORDER BY date_echange DESC, id DESC");
    $st->execute([$p['id']]);
    $lignes = $st->fetchAll(PDO::FETCH_ASSOC);
    $types = cp_types_echange();
    $o = '<div class="card"><div class="card-header"><span class="card-title">Journal des échanges importants</span><span class="badge badge-info">' . count($lignes) . '</span></div>'
       . '<p class="cp-vide" style="margin-bottom:10px;">Une ligne ajoutée ne peut plus être modifiée ni supprimée : le journal reste consultable après la fin du projet.</p>';
    if ($ajouter) {
        $o .= '<details class="cp-plus" style="margin:0 0 14px;"><summary>Ajouter un échange</summary><form method="POST" class="cp-form"><input type="hidden" name="cp_action" value="journal"><div class="cp-ligne">'
            . '<label>Date *<input type="date" name="date_echange" required value="' . date('Y-m-d') . '" max="' . date('Y-m-d') . '"></label><label>Type *<select name="type" required><option value="">Choisir…</option>';
        foreach ($types as $k => $l) if ($k !== 'systeme') $o .= '<option value="' . $k . '">' . $l . '</option>';
        $o .= '</select></label><label>Participants<input type="text" name="participants" maxlength="250"></label></div>'
            . '<label>Résumé *<textarea name="resume" rows="4" required placeholder="Ce qui a été dit et décidé"></textarea></label><div><button class="btn btn-green btn-sm" type="submit">Ajouter au journal</button></div></form></details>';
    }
    if (!$lignes) return $o . '<p class="cp-vide">Aucun échange enregistré.</p></div>';
    $o .= '<ul class="cp-journal">';
    foreach ($lignes as $l) {
        $o .= '<li><b>' . cp_date($l['date_echange']) . '</b> <span class="badge ' . ($l['type'] === 'systeme' ? 'badge-info' : 'badge-success') . '">' . cp_h($types[$l['type']] ?? $l['type']) . '</span> <small>' . cp_h($l['auteur_nom']) . '</small>'
            . '<p>' . nl2br(cp_h($l['resume'])) . '</p>' . ($l['participants'] ? '<small>Participants : ' . cp_h($l['participants']) . '</small>' : '') . '</li>';
    }
    return $o . '</ul></div>';
}
