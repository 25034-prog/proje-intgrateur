<?php
// ============================================================
// config/invitations_partenariat.php — Invitations des étudiants à un projet partenaire
//   destinataires_partenariat = étudiants invités · interets_partenariat = leur réponse
//   interesse = invitation acceptée · pas_interesse = refusée · pas de ligne = sans réponse
// Deux types de partenariat :
//   cible   : invitations à des étudiants choisis un par un
//   filiere : invitation à toute une filière (ou plusieurs), dans les niveaux du projet
// ============================================================
require_once __DIR__ . '/niveau_utilisateur.php';
require_once __DIR__ . '/moyenne_reference.php';
require_once __DIR__ . '/selecteur_etudiants.php';
require_once __DIR__ . '/selection.php';

function iv_types(): array {
    return [
        'cible'   => ['Partenariat ciblé', "J'invite des étudiants choisis un par un."],
        'filiere' => ['Partenariat ouvert à une filière', "J'invite tous les étudiants de la filière, dans les niveaux du projet."],
    ];
}

function iv_installer(PDO $db): void {
    static $fait = false;
    if ($fait) return;
    $fait = true;
    mr_installer($db);
    if (!$db->query("SHOW COLUMNS FROM projets_partenariat LIKE 'type_partenariat'")->fetch())
        $db->exec("ALTER TABLE projets_partenariat ADD COLUMN type_partenariat VARCHAR(10) NULL");
    $cols = $db->query("SHOW COLUMNS FROM destinataires_partenariat")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('date_invitation', $cols, true)) $db->exec("ALTER TABLE destinataires_partenariat ADD COLUMN date_invitation DATETIME NULL");
    if (!in_array('date_relance', $cols, true)) $db->exec("ALTER TABLE destinataires_partenariat ADD COLUMN date_relance DATETIME NULL");
}

/** Étudiants qu'on peut encore inviter (pas en S1 ni en S6, pas déjà invités). */
function iv_disponibles(PDO $db, int $projet_id): array {
    $st = $db->prepare("SELECT e.id, e.utilisateur_id, e.matricule, e.niveau, e.filiere, e.moyenne_bac, e.moyenne_niveau, u.nom, u.prenom,
                               (SELECT p.titre FROM groupes_partenariat_membres m JOIN groupes_partenariat g ON g.id = m.groupe_id AND g.date_cloture IS NULL
                                JOIN projets_partenariat p ON p.id = g.projet_id WHERE m.etudiant_id = e.id LIMIT 1) AS projet_en_cours
                        FROM etudiants e JOIN utilisateurs u ON u.id = e.utilisateur_id
                        LEFT JOIN destinataires_partenariat d ON d.projet_id = ? AND d.etudiant_id = e.id
                        WHERE d.id IS NULL ORDER BY u.nom, u.prenom");
    $st->execute([$projet_id]);
    return array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), fn($e) => mr_peut_projet($e['niveau'])));
}

/** Étudiants invités avec leur réponse : reponse = 'acceptee' | 'refusee' | 'attente'. */
function iv_invites(PDO $db, int $projet_id): array {
    $st = $db->prepare("SELECT e.id, e.utilisateur_id, e.matricule, e.niveau, e.filiere, e.moyenne_bac, e.moyenne_niveau, u.nom, u.prenom, u.email,
                               d.date_invitation, d.date_relance, i.interet, i.date_reponse,
                               (SELECT g.nom FROM groupes_partenariat g JOIN groupes_partenariat_membres gm ON gm.groupe_id = g.id WHERE g.projet_id = d.projet_id AND gm.etudiant_id = e.id LIMIT 1) AS groupe_nom
                        FROM destinataires_partenariat d
                        JOIN etudiants e ON e.id = d.etudiant_id JOIN utilisateurs u ON u.id = e.utilisateur_id
                        LEFT JOIN interets_partenariat i ON i.projet_id = d.projet_id AND i.etudiant_id = d.etudiant_id
                        WHERE d.projet_id = ? ORDER BY u.nom, u.prenom");
    $st->execute([$projet_id]);
    $r = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($r as &$x) $x['reponse'] = ['interesse' => 'acceptee', 'pas_interesse' => 'refusee'][$x['interet'] ?? ''] ?? 'attente';
    return $r;
}
function iv_reponses(): array {
    return ['acceptee' => ['Acceptée', 'badge-success'], 'attente' => ['Sans réponse', 'badge-warning'], 'refusee' => ['Refusée', 'badge-danger']];
}

/**
 * Envoie les invitations d'après le formulaire. Retourne [nombre d'invités, erreur].
 * Le projet passe « publié » à la première invitation.
 */
function iv_inviter(PDO $db, array $p, array $post): array {
    $type = $post['type_partenariat'] ?? '';
    if (!isset(iv_types()[$type])) return [0, "Choisissez le type de partenariat."];
    if (($p['decision'] ?? '') !== 'retenu' && $p['statut'] !== 'approuve') return [0, "Étudiez d'abord le projet et retenez-le avant d'envoyer des invitations."];
    if ($type === 'filiere') {
        $filieres = array_filter((array)($post['filieres'] ?? []), 'is_string');
        $niveaux = array_filter((array)($post['niveaux'] ?? []), 'is_string');
        if (!$filieres) return [0, "Cochez au moins une filière."];
        if (!$niveaux) return [0, "Cochez au moins un niveau."];
        $garder = fn($e) => in_array($e['filiere'], $filieres, true) && in_array(nu_niveau($e['niveau']), $niveaux, true);
    } else {
        $ids = array_flip(array_map('intval', (array)($post['etudiants'] ?? [])));
        if (!$ids) return [0, "Cochez au moins un étudiant à inviter."];
        $garder = fn($e) => isset($ids[(int)$e['id']]);
    }
    $invites = array_filter(iv_disponibles($db, (int)$p['id']), $garder);
    if (!$invites) return [0, "Aucun nouvel étudiant à inviter avec ce choix (déjà invités, ou en S1 ou S6)."];

    $ins = $db->prepare("INSERT IGNORE INTO destinataires_partenariat (projet_id, etudiant_id, date_invitation) VALUES (?, ?, NOW())");
    foreach ($invites as $e) {
        $ins->execute([$p['id'], $e['id']]);
        iv_notifier($db, (int)$e['utilisateur_id'], 'Invitation au projet « ' . $p['titre'] . ' »',
            ($p['organisation'] ?: 'Un partenaire') . ' vous propose le projet « ' . $p['titre'] . ' ». Ouvrez « Projets partenaires » pour accepter ou refuser l\'invitation.');
    }
    $db->prepare("UPDATE projets_partenariat SET type_partenariat = ?, date_approbation = COALESCE(date_approbation, NOW()), statut = 'approuve' WHERE id = ?")->execute([$type, $p['id']]);
    return [count($invites), ''];
}

/** Rappel aux étudiants qui n'ont pas répondu (au plus un par jour et par étudiant). Retourne le nombre. */
function iv_relancer(PDO $db, array $p): int {
    $n = 0;
    $maj = $db->prepare("UPDATE destinataires_partenariat SET date_relance = NOW() WHERE projet_id = ? AND etudiant_id = ?");
    foreach (iv_invites($db, (int)$p['id']) as $e) {
        if ($e['reponse'] !== 'attente' || ($e['date_relance'] && time() - strtotime($e['date_relance']) < 86400)) continue;
        $maj->execute([$p['id'], $e['id']]);
        iv_notifier($db, (int)$e['utilisateur_id'], 'Invitation au projet « ' . $p['titre'] . ' » : rappel', "Vous n'avez pas encore répondu à l'invitation. Ouvrez « Projets partenaires » pour accepter ou refuser.");
        $n++;
    }
    return $n;
}

/** Retire l'invitation d'un étudiant qui n'est pas dans une équipe du projet. */
function iv_retirer(PDO $db, int $projet_id, int $etudiant_id): string {
    $st = $db->prepare("SELECT 1 FROM groupes_partenariat g JOIN groupes_partenariat_membres m ON m.groupe_id = g.id WHERE g.projet_id = ? AND m.etudiant_id = ?");
    $st->execute([$projet_id, $etudiant_id]);
    if ($st->fetchColumn()) return "Cet étudiant est dans une équipe du projet : retirez-le d'abord de l'équipe.";
    $db->prepare("DELETE FROM destinataires_partenariat WHERE projet_id = ? AND etudiant_id = ?")->execute([$projet_id, $etudiant_id]);
    $db->prepare("DELETE FROM interets_partenariat WHERE projet_id = ? AND etudiant_id = ?")->execute([$projet_id, $etudiant_id]);
    return '';
}

function iv_notifier(PDO $db, int $uid, string $titre, string $message): void {
    $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu, lien) VALUES (?, 'projet', ?, ?, 0, 'projets_partenariat.php')")->execute([$uid, mb_substr($titre, 0, 250), $message]);
}

/** Formulaire d'invitation : type de partenariat, puis étudiants un par un ou filières entières. */
function iv_formulaire(PDO $db, array $p): string {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $etudiants = iv_disponibles($db, (int)$p['id']);
    if (!$etudiants) return '<p style="color:var(--text-muted);">Tous les étudiants sont déjà invités.</p>';
    $type = isset(iv_types()[$p['type_partenariat'] ?? '']) ? $p['type_partenariat'] : 'cible';
    $demandes = sel_niveaux($p);
    $o = '<form method="POST" class="iv-form"><input type="hidden" name="action" value="inviter"><div class="iv-types" role="radiogroup" aria-label="Type de partenariat">';
    foreach (iv_types() as $k => [$lib, $desc]) {
        $o .= '<label class="iv-type"><input type="radio" name="type_partenariat" value="' . $k . '" onchange="ivType(this.form)"' . ($k === $type ? ' checked' : '') . '><span><b>' . $h($lib) . '</b><br><small>' . $h($desc) . '</small></span></label>';
    }
    $o .= '</div><div data-type="cible">' . se_tableau($etudiants, $demandes) . '</div>';

    // Filière entière : [filière][niveau] => nombre d'étudiants encore à inviter
    $nb = []; $presents = [];
    foreach ($etudiants as $e) {
        $n = nu_niveau($e['niveau']);
        if ((string)$e['filiere'] === '' || $n === '') continue;
        $nb[$e['filiere']][$n] = ($nb[$e['filiere']][$n] ?? 0) + 1;
        $presents[$n] = true;
    }
    ksort($nb);
    $case = fn($nom, $v, $coche) => '<label class="iv-case"><input type="checkbox" name="' . $nom . '[]" value="' . $h($v) . '" onchange="ivCompter(this.form)"' . ($coche ? ' checked' : '') . '> ' . $h($v) . '</label>';
    $o .= '<div data-type="filiere" data-nb="' . $h(json_encode($nb)) . '"><div class="se-ligne"><b>Filières :</b>';
    foreach (array_keys($nb) as $f) $o .= $case('filieres', $f, false);
    $o .= '</div><div class="se-ligne"><b>Niveaux :</b>';
    foreach (array_keys(nu_niveaux()) as $n) if (isset($presents[$n])) $o .= $case('niveaux', $n, in_array($n, $demandes, true));
    return $o . '</div><p class="iv-total" aria-live="polite"></p></div>'
        . '<button type="submit" class="btn btn-green"><i class="fas fa-paper-plane"></i> Envoyer les invitations</button></form>';
}

/** Styles et script du formulaire d'invitation (à afficher après se_script()). */
function iv_script(): string {
    return <<<'HTML'
<style>
.iv-types{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:10px;margin-bottom:12px}
.iv-type{display:flex;gap:10px;align-items:flex-start;padding:12px 14px;border:1.5px solid var(--border);border-radius:10px;font-size:14px;cursor:pointer}
.iv-type small{color:var(--text-muted)}.iv-type:has(input:checked){border-color:var(--green-main);background:var(--bg)}
.se-ligne .iv-case{padding:7px 12px;border:1.5px solid var(--border);border-radius:8px;background:var(--bg);cursor:pointer}
.iv-total{font-weight:700;font-size:14px;margin:10px 0}.iv-form>button{margin-top:12px}
</style>
<script>
function ivType(f){
  var t=f.querySelector('input[name=type_partenariat]:checked').value;
  f.querySelectorAll('[data-type]').forEach(function(d){d.hidden=d.dataset.type!==t;});
  ivCompter(f);
}
function ivCompter(f){
  var z=f.querySelector('[data-type=filiere]'),nb=JSON.parse(z.dataset.nb),t=0;
  z.querySelectorAll('input[name^=filieres]:checked').forEach(function(a){
    z.querySelectorAll('input[name^=niveaux]:checked').forEach(function(b){t+=(nb[a.value]||{})[b.value]||0;});
  });
  z.querySelector('.iv-total').textContent=t+(t>1?' étudiants recevront l\'invitation':' étudiant recevra l\'invitation');
}
document.querySelectorAll('.iv-form').forEach(function(f){
  ivType(f);
  f.addEventListener('submit',function(e){
    var t=f.querySelector('input[name=type_partenariat]:checked').value,
        n=t==='cible'?f.querySelectorAll('input[name^=etudiants]:checked').length:parseInt(f.querySelector('.iv-total').textContent);
    if(!n){e.preventDefault();alert(t==='cible'?'Cochez au moins un étudiant.':'Cochez au moins une filière et un niveau.');}
    else if(!confirm('Envoyer l\'invitation à '+n+' étudiant'+(n>1?'s':'')+' ?'))e.preventDefault();
  });
});
</script>
HTML;
}
