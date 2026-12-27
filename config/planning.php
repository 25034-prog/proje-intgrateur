<?php
/**
 * Emploi du temps des soutenances (automatique).
 * - Un jury (communauté) = enseignants + date de début/fin + salle. Aucun groupe n'y est rattaché à la main.
 * - Chaque jury offre des créneaux de 15 min séparés de 5 min (8h15-8h30, 8h35-8h50, …) dans sa fenêtre.
 * - Les groupes « prêts à soutenir » (G1, G2, G3… par ordre croissant) prennent les créneaux libres, du plus tôt au plus tard ;
 *   à heure égale, la salle départage (plusieurs jurys peuvent siéger en parallèle).
 * - Une affectation déjà faite est conservée tant que son créneau existe encore ; sinon le groupe est replacé automatiquement.
 */
require_once __DIR__ . '/soutenance.php';

const PL_DUREE = 15;   // minutes de soutenance par groupe
const PL_PAUSE = 5;    // minutes entre deux groupes

function planning_installer(PDO $db): void {
    try {
        sout_installer($db);
        $col = $db->query("SHOW COLUMNS FROM jury_membres LIKE 'salle'")->fetch();
        if (!$col) $db->exec("ALTER TABLE jury_membres ADD COLUMN salle VARCHAR(60) DEFAULT NULL");
        $db->exec("CREATE TABLE IF NOT EXISTS soutenance_creneaux (
            id INT AUTO_INCREMENT PRIMARY KEY,
            equipe_id INT NOT NULL,
            communaute_id INT NOT NULL,
            debut DATETIME NOT NULL,
            UNIQUE KEY uq_equipe (equipe_id),
            UNIQUE KEY uq_creneau (communaute_id, debut)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e) { /* silencieux */ }
}

/** Tri naturel des groupes : G1, G2, G3, …, G10. */
function planning_cmp(array $a, array $b): int { return strnatcasecmp($a['nom'], $b['nom']); }

/** Jurys en cours ou à venir, avec leurs créneaux. */
function planning_jurys(PDO $db): array {
    $rows = $db->query("SELECT j.id, j.enseignant_id, j.communaute_id, j.date_debut, j.date_fin, j.salle, u.nom, u.prenom
        FROM jury_membres j JOIN enseignants e ON e.id = j.enseignant_id JOIN utilisateurs u ON u.id = e.utilisateur_id
        WHERE j.date_fin >= NOW() ORDER BY j.communaute_id, u.nom, u.prenom")->fetchAll();
    $jurys = [];
    foreach ($rows as $r) {
        $cid = (int)($r['communaute_id'] ?: $r['id']);
        if (!isset($jurys[$cid])) $jurys[$cid] = ['id' => $cid, 'debut' => $r['date_debut'], 'fin' => $r['date_fin'], 'salle' => trim((string)$r['salle']), 'membres' => [], 'ens_ids' => [], 'creneaux' => []];
        $jurys[$cid]['membres'][] = $r['prenom'] . ' ' . $r['nom'];
        $jurys[$cid]['ens_ids'][] = (int)$r['enseignant_id'];
    }
    foreach ($jurys as &$j) {
        $d0 = strtotime($j['debut']); $d1 = strtotime($j['fin']);
        if (date('Y-m-d', $d0) === date('Y-m-d', $d1) || date('H:i', $d1) <= date('H:i', $d0)) {
            // même jour (ou plage continue) : créneaux du début à la fin
            $t = $d0;
            while ($t + PL_DUREE * 60 <= $d1) { $j['creneaux'][] = date('Y-m-d H:i:s', $t); $t += (PL_DUREE + PL_PAUSE) * 60; }
        } else {
            // plusieurs jours : chaque jour, de l'heure de début à l'heure de fin (pas de soutenance la nuit)
            $h0 = date('H:i:s', $d0); $h1 = date('H:i:s', $d1);
            for ($d = strtotime(date('Y-m-d', $d0)); $d <= strtotime(date('Y-m-d', $d1)); $d = strtotime('+1 day', $d)) {
                $t = strtotime(date('Y-m-d', $d) . ' ' . $h0); $fin_j = strtotime(date('Y-m-d', $d) . ' ' . $h1);
                while ($t + PL_DUREE * 60 <= $fin_j) { $j['creneaux'][] = date('Y-m-d H:i:s', $t); $t += (PL_DUREE + PL_PAUSE) * 60; }
            }
        }
    }
    unset($j);
    return $jurys;
}

/** Le créneau [ts, ts+15 min] tient-il dans la plage du jury (heures de chaque jour si plusieurs jours) ? */
function planning_dans_plage(array $j, int $ts): bool {
    $fin_ts = $ts + PL_DUREE * 60;
    $d0 = strtotime($j['debut']); $d1 = strtotime($j['fin']);
    if (date('Y-m-d', $d0) === date('Y-m-d', $d1) || date('H:i', $d1) <= date('H:i', $d0)) return $ts >= $d0 && $fin_ts <= $d1;
    $jour = date('Y-m-d', $ts);
    if ($jour < date('Y-m-d', $d0) || $jour > date('Y-m-d', $d1)) return false;
    return $ts >= strtotime($jour . ' ' . date('H:i:s', $d0)) && $fin_ts <= strtotime($jour . ' ' . date('H:i:s', $d1));
}

/** Un autre groupe occupe-t-il déjà ce jury (même salle) sur ce créneau ? */
function planning_chevauche(PDO $db, int $cid, int $ts, int $sauf_equipe = 0): bool {
    $st = $db->prepare("SELECT debut FROM soutenance_creneaux WHERE communaute_id = ? AND equipe_id <> ?");
    $st->execute([$cid, $sauf_equipe]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $d) {
        $a = strtotime($d);
        if ($ts < $a + PL_DUREE * 60 && $ts + PL_DUREE * 60 > $a) return true;
    }
    return false;
}

/** Prochain créneau libre (grille 15 min + 5 min) d'un jury, ou null. */
function planning_prochain(PDO $db, array $j): ?string {
    foreach ($j['creneaux'] as $c) {
        if (strtotime($c) + PL_DUREE * 60 <= time()) continue;
        if (!planning_chevauche($db, (int)$j['id'], strtotime($c))) return $c;
    }
    return null;
}

/** Placement MANUEL par l'administrateur. Retourne un message d'erreur ('' si OK). */
function planning_enregistrer(PDO $db, int $equipe_id, int $cid, string $debut): string {
    $jurys = planning_jurys($db);
    $ts = strtotime(str_replace('T', ' ', $debut));
    if (!$ts) return "Date et heure invalides.";
    if (!isset($jurys[$cid])) return "Choisissez un jury en cours.";
    $pret = $db->prepare("SELECT 1 FROM soutenance_pret WHERE equipe_id = ?"); $pret->execute([$equipe_id]);
    if (!$pret->fetchColumn()) return "Ce groupe n'est pas déclaré prêt à soutenir : il ne peut pas être planifié.";
    if (!planning_dans_plage($jurys[$cid], $ts)) return "Ce créneau est en dehors de la plage du jury (" . date('d/m/Y H:i', strtotime($jurys[$cid]['debut'])) . " → " . date('d/m/Y H:i', strtotime($jurys[$cid]['fin'])) . ").";
    if (planning_chevauche($db, $cid, $ts, $equipe_id)) return "Ce créneau est déjà pris dans la salle de ce jury (un groupe soutient à cette heure).";
    $db->prepare("DELETE FROM soutenance_creneaux WHERE equipe_id = ?")->execute([$equipe_id]);
    $db->prepare("INSERT INTO soutenance_creneaux (equipe_id, communaute_id, debut) VALUES (?, ?, ?)")->execute([$equipe_id, $cid, date('Y-m-d H:i:s', $ts)]);
    // prévenir les étudiants du groupe
    $q = $db->prepare("SELECT eq.nom, et.utilisateur_id FROM membres_equipe me JOIN etudiants et ON et.id = me.etudiant_id JOIN equipes eq ON eq.id = me.equipe_id
                       WHERE me.equipe_id = ? AND me.etudiant_id NOT IN (SELECT etudiant_id FROM soutenance_exclusions WHERE equipe_id = ?)");
    $q->execute([$equipe_id, $equipe_id]);
    foreach ($q->fetchAll() as $m) {
        $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu) VALUES (?, 'soutenance', ?, ?, 0)")
           ->execute([$m['utilisateur_id'], 'Votre soutenance est planifiée', 'Groupe ' . $m['nom'] . ' : ' . date('d/m/Y', $ts) . ' de ' . date('H:i', $ts) . ' à ' . date('H:i', $ts + PL_DUREE * 60)
                      . ($jurys[$cid]['salle'] !== '' ? ', salle ' . $jurys[$cid]['salle'] : '') . '. Soyez présents quelques minutes avant.']);
    }
    return '';
}
function planning_retirer(PDO $db, int $equipe_id): void { $db->prepare("DELETE FROM soutenance_creneaux WHERE equipe_id = ?")->execute([$equipe_id]); }

/**
 * Lit l'emploi du temps. Tous les groupes avec projet sont listés (G1, G2, … par ordre croissant) ;
 * seuls les groupes « prêts » peuvent être placés. $auto = true : place automatiquement (bouton « Proposer »)
 * les groupes prêts qui n'ont pas de créneau valide, dans l'ordre G1, G2…, sur les créneaux libres les plus tôt.
 */
function planning_calculer(PDO $db, bool $auto = false): array {
    planning_installer($db);
    $groupes = $db->query("SELECT eq.id, eq.nom, p.titre, (sp.id IS NOT NULL) AS pret FROM equipes eq JOIN projets p ON p.id = eq.projet_id LEFT JOIN soutenance_pret sp ON sp.equipe_id = eq.id WHERE eq.archivee = 0")->fetchAll();
    usort($groupes, 'planning_cmp');
    $jurys = planning_jurys($db);
    $aff = [];
    $prets = [];
    foreach ($groupes as $g) if ($g['pret']) $prets[(int)$g['id']] = true;
    foreach ($db->query("SELECT equipe_id, communaute_id, debut FROM soutenance_creneaux")->fetchAll() as $c) {
        if (isset($prets[(int)$c['equipe_id']])) $aff[(int)$c['equipe_id']] = [(int)$c['communaute_id'], $c['debut']];
        else $db->prepare("DELETE FROM soutenance_creneaux WHERE equipe_id = ?")->execute([(int)$c['equipe_id']]);   // groupe plus prêt / disparu
    }
    $valide = function ($eq) use (&$aff, $jurys, $groupes) {
        if (!isset($aff[$eq])) return false;
        [$cid, $d] = $aff[$eq];
        return isset($jurys[$cid]) && planning_dans_plage($jurys[$cid], strtotime($d));
    };
    if ($auto) {
        $libres = [];
        foreach ($jurys as $cid => $j) foreach ($j['creneaux'] as $c) {
            if (strtotime($c) + PL_DUREE * 60 <= time() || planning_chevauche($db, $cid, strtotime($c))) continue;
            $libres[] = ['cid' => $cid, 'debut' => $c, 'salle' => $j['salle']];
        }
        usort($libres, function ($a, $b) { return strcmp($a['debut'], $b['debut']) ?: (strnatcasecmp($a['salle'], $b['salle']) ?: ($a['cid'] <=> $b['cid'])); });
        foreach ($groupes as $g) {
            $id = (int)$g['id'];
            if (!$g['pret'] || $valide($id)) continue;
            $s = array_shift($libres);
            if (!$s) break;
            $db->prepare("DELETE FROM soutenance_creneaux WHERE equipe_id = ?")->execute([$id]);
            $db->prepare("INSERT INTO soutenance_creneaux (equipe_id, communaute_id, debut) VALUES (?, ?, ?)")->execute([$id, $s['cid'], $s['debut']]);
            $aff[$id] = [$s['cid'], $s['debut']];
        }
    }
    // synchroniser « groupes à noter » de chaque enseignant de jury
    foreach ($jurys as $cid => $j) {
        $mes = [];
        foreach ($groupes as $g) if ($g['pret'] && isset($aff[(int)$g['id']]) && $aff[(int)$g['id']][0] === $cid && $valide((int)$g['id'])) $mes[] = (int)$g['id'];
        foreach ($j['ens_ids'] as $eid) {
            $db->prepare("DELETE FROM jury_groupes WHERE enseignant_id = ?")->execute([$eid]);
            foreach ($mes as $eq) $db->prepare("INSERT IGNORE INTO jury_groupes (enseignant_id, equipe_id) VALUES (?, ?)")->execute([$eid, $eq]);
        }
    }
    $exclus = [];
    foreach ($db->query("SELECT equipe_id, etudiant_id FROM soutenance_exclusions")->fetchAll() as $x) $exclus[(int)$x['equipe_id']][(int)$x['etudiant_id']] = true;
    $lignes = [];
    foreach ($groupes as $g) {
        $id = (int)$g['id'];
        $m = $db->prepare("SELECT et.id, CONCAT(et.matricule, ' · ', u.prenom, ' ', u.nom) AS matricule FROM membres_equipe me JOIN etudiants et ON et.id = me.etudiant_id JOIN utilisateurs u ON u.id = et.utilisateur_id WHERE me.equipe_id = ? ORDER BY et.matricule");
        $m->execute([$id]);
        $mats = []; $retires = [];
        foreach ($m->fetchAll() as $r) { if (isset($exclus[$id][(int)$r['id']])) $retires[] = $r['matricule']; else $mats[] = $r['matricule']; }
        $l = ['equipe_id' => $id, 'nom' => $g['nom'], 'titre' => $g['titre'], 'matricules' => $mats, 'retires' => $retires, 'pret' => (bool)$g['pret'],
              'salle' => null, 'jury' => [], 'debut' => null, 'fin' => null, 'communaute_id' => null, 'invalide' => false];
        if (isset($aff[$id])) {
            [$cid, $d] = $aff[$id];
            if ($valide($id)) {
                $l['communaute_id'] = $cid; $l['salle'] = $jurys[$cid]['salle']; $l['jury'] = $jurys[$cid]['membres'];
                $l['debut'] = $d; $l['fin'] = date('Y-m-d H:i:s', strtotime($d) + PL_DUREE * 60);
            } else { $l['invalide'] = true; }
        }
        $lignes[] = $l;
    }
    return $lignes;
}

/** HTML du tableau « Emploi du temps ». $edition (admin) : ['jurys' => planning_jurys(), 'suggest' => [cid => prochain créneau]]. */
function planning_html(array $lignes, array $mes_ids = [], ?array $edition = null): string {
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $jours = ['Dimanche','Lundi','Mardi','Mercredi','Jeudi','Vendredi','Samedi'];
    $nc = $edition ? 8 : 7;
    ob_start(); ?>
<style>
.pl-wrap{overflow-x:auto;border-radius:12px;box-shadow:0 2px 10px rgba(26,58,143,.15);}
.pl-tab{width:100%;border-collapse:collapse;background:#fff;border:2px solid #1a3a8f;min-width:900px;}
.pl-tab th{background:#1a3a8f;color:#fff;text-align:center;font-size:13px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;padding:12px 10px;border:1px solid #fff;white-space:nowrap;}
.pl-tab td{padding:10px 12px;border:1.5px solid #1a3a8f;font-size:13px;color:#0d2461;background:#fff;vertical-align:middle;}
.pl-tab tbody tr:nth-child(even) td{background:#eef2fb;}
.pl-tab tr.jour td{background:#cfdcf7 !important;color:#0d2461;font-weight:800;text-align:left;font-size:13px;letter-spacing:.03em;}
.pl-tab tr.moi td{background:#d9f5e0 !important;}
.pl-tab td.c{text-align:center;}
.pl-tab .grp{font-size:16px;font-weight:800;color:#1a3a8f;}
.pl-tab .mat{display:inline-block;background:#fff;border:1px solid #1a3a8f;color:#1a3a8f;border-radius:6px;padding:1px 7px;margin:2px 3px 0 0;font-size:12px;font-weight:600;}
.pl-tab .mat.ret{background:#fee2e2;border-color:#ef4444;color:#991b1b;text-decoration:line-through;}
.pl-tab .salle{display:inline-block;background:#1a3a8f;color:#fff;border-radius:8px;padding:4px 12px;font-weight:800;}
.pl-non{color:#92400e;font-weight:600;}
.pl-heure{font-weight:800;white-space:nowrap;color:#0d2461;}
.pl-tab tr.nonpret td{background:#f3f4f6 !important;color:#6b7280;}
.pl-tab tr.nonpret .grp{color:#6b7280;}
.pl-tab .badge-pl{display:inline-block;border-radius:999px;padding:2px 10px;font-size:11px;font-weight:700;}
.pl-tab .badge-pl.ok{background:#d1fae5;color:#065f46;} .pl-tab .badge-pl.no{background:#e5e7eb;color:#4b5563;} .pl-tab .badge-pl.warn{background:#fef3c7;color:#92400e;}
.pl-tab form{display:flex;flex-direction:column;gap:6px;min-width:190px;}
.pl-tab select,.pl-tab input[type=datetime-local]{padding:5px 8px;border:1.5px solid #1a3a8f;border-radius:8px;background:#fff;color:#0d2461;font-size:12px;font-family:inherit;}
.pl-tab .pl-btn{border:0;border-radius:8px;padding:6px 10px;font-weight:700;font-size:12px;cursor:pointer;color:#fff;background:#1a3a8f;} .pl-tab .pl-btn.rouge{background:#dc2626;} .pl-tab .pl-btn.vert{background:#2db34a;}
</style>
<div class="pl-wrap"><table class="pl-tab">
<thead><tr><th>Groupe</th><th>Projet</th><th>Salle</th><th>Jury (soutenants)</th><th>Date</th><th>Début</th><th>Fin</th><?php if ($edition): ?><th>Planifier</th><?php endif; ?></tr></thead>
<tbody>
<?php foreach ($lignes as $l): $pl = (bool)$l['debut']; ?>
<tr class="<?= !$l['pret'] ? 'nonpret' : (in_array($l['equipe_id'], $mes_ids, true) ? 'moi' : '') ?>">
  <td><span class="grp"><?= $e($l['nom']) ?></span> <?= $l['pret'] ? '<span class="badge-pl ok">Prêt</span>' : '<span class="badge-pl no">Pas prêt</span>' ?><br>
    <?php foreach ($l['matricules'] as $m): ?><span class="mat"><?= $e($m) ?></span><?php endforeach; ?>
    <?php foreach ($l['retires'] as $m): ?><span class="mat ret" title="Retiré de la soutenance"><?= $e($m) ?></span><?php endforeach; ?></td>
  <td><?= $e($l['titre']) ?></td>
  <?php if ($pl): ?>
  <td class="c"><?= $l['salle'] !== '' ? '<span class="salle">' . $e($l['salle']) . '</span>' : '<span class="pl-non">à définir</span>' ?></td>
  <td><?= $e(implode(', ', $l['jury'])) ?></td>
  <td class="c pl-heure"><?= $jours[(int)date('w', strtotime($l['debut']))] ?> <?= date('d/m/Y', strtotime($l['debut'])) ?></td>
  <td class="c pl-heure"><?= date('H:i', strtotime($l['debut'])) ?></td>
  <td class="c pl-heure"><?= date('H:i', strtotime($l['fin'])) ?></td>
  <?php elseif (!$l['pret']): ?>
  <td colspan="5" style="text-align:center;">Pas encore déclaré prêt à soutenir par l'enseignant — non planifié</td>
  <?php elseif ($l['invalide']): ?>
  <td colspan="5" class="pl-non">Créneau à replacer (le jury ou sa plage a changé)</td>
  <?php else: ?>
  <td colspan="5" class="pl-non">Prêt à soutenir — pas encore planifié</td>
  <?php endif; ?>
  <?php if ($edition): ?>
  <td>
    <?php if ($l['pret'] && $edition['jurys']): $def = $edition['suggest'][array_key_first($edition['jurys'])] ?? ''; ?>
    <form method="POST">
      <input type="hidden" name="action" value="placer"><input type="hidden" name="equipe_id" value="<?= (int)$l['equipe_id'] ?>">
      <select name="communaute_id" onchange="plSuggere(this)"><?php foreach ($edition['jurys'] as $cid => $j): ?>
        <option value="<?= (int)$cid ?>" data-next="<?= $e(isset($edition['suggest'][$cid]) ? date('Y-m-d\TH:i', strtotime($edition['suggest'][$cid])) : '') ?>" <?= (int)$l['communaute_id'] === (int)$cid ? 'selected' : '' ?>>Salle <?= $e($j['salle'] ?: '?') ?> — <?= $e(implode(', ', $j['membres'])) ?></option><?php endforeach; ?></select>
      <input type="datetime-local" name="debut" required value="<?= $pl ? date('Y-m-d\TH:i', strtotime($l['debut'])) : ($def ? date('Y-m-d\TH:i', strtotime($def)) : '') ?>">
      <button class="pl-btn vert" type="submit"><?= $pl ? 'Modifier' : 'Placer' ?> (15 min)</button>
    </form>
    <?php if ($pl || $l['invalide']): ?><form method="POST" style="margin-top:4px;"><input type="hidden" name="action" value="retirer"><input type="hidden" name="equipe_id" value="<?= (int)$l['equipe_id'] ?>"><button class="pl-btn rouge" type="submit">Retirer le créneau</button></form><?php endif; ?>
    <?php elseif ($l['pret']): ?><span class="pl-non">Nommez d'abord un jury</span>
    <?php else: ?>—<?php endif; ?>
  </td>
  <?php endif; ?>
</tr>
<?php endforeach; ?>
<?php if (!$lignes): ?><tr><td colspan="<?= $nc ?>" style="color:var(--text-muted);">Aucun groupe avec projet pour le moment.</td></tr><?php endif; ?>
</tbody></table></div>
<?php if ($edition): ?><script>function plSuggere(sel){var o=sel.options[sel.selectedIndex];var i=sel.form.querySelector('input[name=debut]');if(o.dataset.next&&!i.dataset.touched){i.value=o.dataset.next;}}</script><?php endif; ?>
<?php return ob_get_clean();
}
