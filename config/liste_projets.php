<?php
// ============================================================
// config/liste_projets.php — Liste des projets partenaires, présentée comme une feuille Excel
//   Filtres (année, partenaire, domaine), recherche immédiate, tri par colonne, titres et noms toujours visibles.
//   Un clic sur le nom ouvre la carte du projet, où se trouvent les détails et les messages.
// ============================================================
require_once __DIR__ . '/devlab.php';
require_once __DIR__ . '/selecteur_etudiants.php';   // tri des tableaux « tri »

/** Filtres lus dans l'adresse : annee, org, domaine (une valeur inconnue est ignorée). */
function lp_filtres(PDO $db): array {
    $lire = fn($k) => is_string($_GET[$k] ?? '') ? trim($_GET[$k] ?? '') : '';
    $f = ['annee' => $lire('annee'), 'org' => $lire('org'), 'domaine' => $lire('domaine')];
    if (!in_array($f['annee'], dl_annees($db), true)) $f['annee'] = '';
    if (!in_array($f['domaine'], array_merge(dm_liste(), ['Non classé']), true)) $f['domaine'] = '';
    return $f;
}

function lp_barre(PDO $db, array $f, string $onglet, string $actions): string {
    $sel = function (string $nom, string $lib, string $tous, array $options) use ($f) {
        $o = '<label>' . $lib . ' <select name="' . $nom . '" onchange="this.form.submit()"><option value="">' . $tous . '</option>';
        foreach ($options as $v => $l) $o .= '<option value="' . ev_h($v) . '"' . ((string)$v === $f[$nom] ? ' selected' : '') . '>' . ev_h($l) . '</option>';
        return $o . '</select></label>';
    };
    $orgs = array_keys(dl_organisations(dl_projets($db)));
    natcasesort($orgs);
    $annees = dl_annees($db);
    $domaines = array_merge(dm_liste(), ['Non classé']);
    return '<form method="GET" class="lp-barre"><input type="hidden" name="onglet" value="' . ev_h($onglet) . '">'
        . $sel('annee', 'Année universitaire', 'Toutes', array_combine($annees, $annees))
        . $sel('org', 'Partenaire', 'Tous', array_combine($orgs, $orgs))
        . $sel('domaine', 'Domaine', 'Tous', array_combine($domaines, $domaines))
        . (array_filter($f) ? '<a class="btn btn-danger btn-sm" href="?onglet=' . ev_h($onglet) . '">Effacer les filtres</a>' : '')
        . '<span class="lp-actions">' . $actions . '</span></form>';
}

function lp_tableau(array $projets): string {
    $h = 'ev_h';
    $periodes = ['S1' => 'Semestre 1', 'S2' => 'Semestre 2', 'annuel' => 'Annuel'];
    $o = '<div class="card"><div class="lp-outils"><input type="search" id="lpQ" placeholder="Rechercher un projet, un partenaire…" aria-label="Rechercher dans la liste"><b id="lpNb" aria-live="polite"></b></div>'
       . '<div class="lp-cadre"><table class="tri lp" id="lpTable"><thead><tr><th class="no-tri lp-n">N°</th><th>Nom du projet</th><th>Partenaire</th><th>Domaine</th><th>Début</th><th data-d="asc">Fin</th><th>Étudiants</th><th data-d="asc">Situation</th><th>Étape</th><th>Semestre</th><th>Année</th></tr></thead><tbody>';
    $gravite = ['critique' => 0, 'attention' => 1, 'normale' => 2, 'attente' => 3, 'termine' => 4, 'refuse' => 5];
    foreach ($projets as $i => $p) {
        [$el, $ec] = dl_etapes()[$p['etape']];
        $j = cp_jours_restants($p);
        $o .= '<tr data-q="' . $h(mb_strtolower($p['reference'] . ' ' . $p['titre'] . ' ' . $p['organisation_nom'] . ' ' . $p['domaine_classe'] . ' ' . $p['encadrants'])) . '"><td class="lp-n">' . ($i + 1) . '</td>'
            . '<td title="' . $h($p['titre']) . '"><a href="fiche_projet.php?id=' . (int)$p['id'] . '">' . $h($p['reference']) . '</a></td>'
            . '<td title="' . $h($p['organisation_nom']) . '">' . $h($p['organisation_nom']) . '</td><td>' . $h($p['domaine_classe']) . '</td>'
            . '<td data-v="' . str_replace('-', '', (string)$p['date_debut']) . '">' . cp_date($p['date_debut']) . '</td>'
            . '<td data-v="' . str_replace('-', '', (string)$p['date_fin']) . '"' . ($p['etape'] === 'en_cours' && $j !== null && $j < 0 ? ' class="lp-retard"' : '') . '>' . cp_date($p['date_fin']) . '</td>'
            . '<td class="lp-nb">' . $p['nb_etudiants'] . '</td><td data-v="' . $gravite[$p['situation']['code']] . '">' . ($p['etape'] === 'en_cours' ? cp_badge_situation($p['situation']) : '—') . '</td>'
            . '<td><span class="badge ' . $ec . '">' . $h($el) . '</span></td><td>' . ($periodes[$p['periode']] ?? '—') . '</td><td>' . $h($p['annee']) . '</td></tr>';
    }
    return $o . '</tbody></table>' . ($projets ? '' : '<p style="padding:20px;color:var(--text-muted);">Aucun projet avec ces filtres.</p>') . '</div></div>';
}

function lp_css(): string {
    return '<style>
.lp-barre{display:flex;gap:12px;flex-wrap:wrap;align-items:center;margin-bottom:16px;padding:12px 14px;background:var(--surface);border:1px solid var(--border);border-radius:12px}
.lp-barre label{display:flex;gap:6px;align-items:center;font-size:13px;font-weight:600}.lp-barre select{padding:7px 10px;max-width:210px;border:1.5px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);font-family:inherit}
.lp-actions{margin-left:auto;display:flex;gap:8px}
.lp-outils{display:flex;gap:12px;align-items:center;margin-bottom:12px;font-size:13px}.lp-outils input{flex:1;max-width:420px;padding:9px 12px;border:1.5px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);font-family:inherit}
.lp-cadre{max-height:72vh;overflow:auto;border:1px solid var(--border)}
table.lp{border-collapse:separate;border-spacing:0;font-size:13px}
table.lp th,table.lp td{padding:6px 10px;border-right:1px solid var(--border);border-bottom:1px solid var(--border);white-space:nowrap;max-width:320px;overflow:hidden;text-overflow:ellipsis}
table.lp thead th{position:sticky;top:0;z-index:2}
table.lp td{background:var(--surface)}table.lp tbody tr:hover td{background:var(--blue-light)}[data-theme="dark"] table.lp tbody tr:hover td{background:var(--bg)}
table.lp .lp-n{width:44px;min-width:44px;text-align:right;color:var(--text-muted);position:sticky;left:0}table.lp thead .lp-n{color:#fff;z-index:3}
table.lp th:nth-child(2),table.lp td:nth-child(2){position:sticky;left:44px;z-index:1}table.lp thead th:nth-child(2){z-index:3}
table.lp td a{color:var(--text-sec);font-weight:600}
table.lp .lp-nb{text-align:right}table.lp .lp-retard{color:#b91c1c;font-weight:700}
@media(max-width:768px){table.lp th:nth-child(2),table.lp td:nth-child(2){position:static}table.lp thead th:nth-child(2){position:sticky;left:auto}}
</style>';
}

function lp_script(): string {
    return se_script() . <<<'HTML'
<script>
(function(){
  var q=document.getElementById('lpQ'),t=document.getElementById('lpTable');
  function maj(){
    var v=q.value.trim().toLowerCase(),n=0;
    Array.from(t.tBodies[0].rows).forEach(function(r){r.hidden=r.dataset.q.indexOf(v)<0;if(!r.hidden)r.cells[0].textContent=++n;});
    document.getElementById('lpNb').textContent=n+(n>1?' projets':' projet');
  }
  q.addEventListener('input',maj);t.addEventListener('trie',maj);maj();
})();
</script>
HTML;
}
