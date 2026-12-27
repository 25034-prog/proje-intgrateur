<?php
// ============================================================
// config/selecteur_etudiants.php — Choisir des étudiants un par un (invitations aux projets partenaires)
//   1. Une liste déroulante choisit le niveau (ou un seul semestre) : le tableau montre ses étudiants.
//   2. Le tableau affiche la moyenne prise en compte et se trie en cliquant sur les titres des colonnes.
//   3. Les étudiants cochés le restent quand on change de niveau ; « Annuler la sélection » les décoche tous.
// ============================================================
require_once __DIR__ . '/niveau_utilisateur.php';
require_once __DIR__ . '/moyenne_reference.php';

/** Liste déroulante des niveaux et de leurs semestres, avec le nombre d'étudiants. $niveaux : niveaux demandés par le projet. */
function se_liste_niveaux(array $etudiants, array $niveaux): string {
    $nb = [];
    foreach ($etudiants as $e) {
        $n = nu_niveau($e['niveau']);
        $nb[$n] = ($nb[$n] ?? 0) + 1;
        if ($e['niveau'] !== $n) $nb[$e['niveau']] = ($nb[$e['niveau']] ?? 0) + 1;
    }
    $choisi = '';
    foreach ($niveaux as $n) if (!empty($nb[$n])) { $choisi = $n; break; }
    $o = '<select class="se-n" onchange="seFiltrer(this.closest(\'.se-zone\'))"><option value="">Tous les niveaux (' . count($etudiants) . ')</option>';
    foreach (nu_niveaux() as $n => $semestres) {
        if (empty($nb[$n])) continue;
        $o .= '<optgroup label="' . $n . (in_array($n, $niveaux, true) ? ' — demandé par le projet' : '') . '"><option value="' . $n . '"' . ($n === $choisi ? ' selected' : '') . '>' . $n . ' (' . $nb[$n] . ')</option>';
        foreach (array_keys($semestres) as $s) if (!empty($nb[$s])) $o .= '<option value="' . $s . '">' . nu_libelle($s) . ' (' . $nb[$s] . ')</option>';
        $o .= '</optgroup>';
    }
    return $o . '</select>';
}

/** Tableau de choix. $etudiants : id, matricule, niveau, filiere, nom, prenom, moyenne_bac, moyenne_niveau, projet_en_cours. */
function se_tableau(array $etudiants, array $niveaux): string {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $filieres = array_unique(array_filter(array_column($etudiants, 'filiere')));
    sort($filieres);

    $o = '<div class="se-zone"><div class="se-ligne"><label>Niveau ' . se_liste_niveaux($etudiants, $niveaux) . '</label>';
    if (count($filieres) > 1) {
        $o .= '<label>Filière <select class="se-f" onchange="seFiltrer(this.closest(\'.se-zone\'))"><option value="">Toutes</option>';
        foreach ($filieres as $f) $o .= '<option>' . $h($f) . '</option>';
        $o .= '</select></label>';
    }
    $o .= '<input type="search" class="se-q" placeholder="Nom ou matricule…" aria-label="Rechercher par nom ou matricule" oninput="seFiltrer(this.closest(\'.se-zone\'))" onkeydown="if(event.key===\'Enter\')event.preventDefault()"></div>'
        . '<div class="se-ligne"><b class="se-total" aria-live="polite"></b>'
        . '<button type="button" class="btn btn-primary btn-sm" onclick="seCocher(this.closest(\'.se-zone\'))">Sélectionner les étudiants affichés</button>'
        . '<button type="button" class="btn btn-danger btn-sm" onclick="seAnnuler(this.closest(\'.se-zone\'))">Annuler la sélection</button>'
        . '<label class="se-coches"><input type="checkbox" class="se-c" onchange="seFiltrer(this.closest(\'.se-zone\'))"> Voir seulement la sélection</label></div>';

    $o .= '<div class="se-cadre"><table class="tri"><thead><tr><th class="no-tri" aria-label="Choisir"></th><th>Matricule</th><th>Étudiant</th><th>Niveau</th><th>Filière</th><th data-sens="desc" aria-sort="descending">Moyenne prise en compte</th><th>Projet partenaire en cours</th></tr></thead><tbody>';
    usort($etudiants, fn($a, $b) => (float)$b['moyenne_bac'] <=> (float)$a['moyenne_bac']);
    foreach ($etudiants as $e) {
        $o .= '<tr class="se-etu" data-n="' . nu_niveau($e['niveau']) . '" data-s="' . $h($e['niveau']) . '" data-f="' . $h($e['filiere']) . '" data-q="' . $h(mb_strtolower($e['prenom'] . ' ' . $e['nom'] . ' ' . $e['prenom'] . ' ' . $e['matricule'])) . '">'
            . '<td><input type="checkbox" name="etudiants[]" value="' . (int)$e['id'] . '" aria-label="' . $h($e['prenom'] . ' ' . $e['nom'] . ' ' . $e['matricule']) . '" onchange="seCompter(this.closest(\'.se-zone\'))"></td>'
            . '<td>' . $h($e['matricule']) . '</td><td><b>' . $h($e['prenom'] . ' ' . $e['nom']) . '</b></td>'
            . '<td data-v="' . ($e['niveau'] === 'M2' ? 9 : (int)substr($e['niveau'], 1)) . '">' . $h(nu_libelle($e['niveau'])) . '</td><td>' . $h($e['filiere'] ?: '—') . '</td>'
            . '<td data-v="' . (float)$e['moyenne_bac'] . '">' . mr_html($e) . '</td>'
            . '<td>' . (empty($e['projet_en_cours']) ? '—' : $h($e['projet_en_cours'])) . '</td></tr>';
    }
    return $o . '</tbody></table><p class="se-vide" hidden>Aucun étudiant ne correspond.</p></div></div>';
}

/** Styles et script (tableau de choix + tri des tableaux « tri ») : à afficher une fois par page, après les tableaux. */
function se_script(): string {
    return <<<'HTML'
<style>
.se-ligne{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin:10px 0;font-size:13px}
.se-ligne label{display:flex;gap:6px;align-items:center;font-weight:600}
.se-ligne select,.se-q{padding:8px 10px;border:1.5px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);font-family:inherit;font-size:13px}
.se-q{flex:1;min-width:200px}
.se-ligne .se-coches{font-weight:400;cursor:pointer}
.se-cadre{max-height:440px;overflow:auto;border:1px solid var(--border);border-radius:8px}
.se-cadre td{padding:7px 12px;font-size:13px}.se-cadre thead th{position:sticky;top:0;z-index:1}
.se-etu{cursor:pointer}.se-vide{font-size:13px;color:var(--text-muted);padding:12px}
table.tri th:not(.no-tri){cursor:pointer;user-select:none;white-space:nowrap}
table.tri th:not(.no-tri)::after{content:' ↕';opacity:.55}
table.tri th[data-sens=asc]::after{content:' ↑';opacity:1}table.tri th[data-sens=desc]::after{content:' ↓';opacity:1}
</style>
<script>
function seCompter(z){
  var t=0,caches=0;
  z.querySelectorAll('.se-etu').forEach(function(l){if(l.querySelector('input').checked){t++;if(l.hidden)caches++;}});
  z.querySelector('.se-total').textContent=(t===0?'Aucun étudiant sélectionné':t+(t>1?' étudiants sélectionnés':' étudiant sélectionné'))+(caches?' (dont '+caches+' hors de la liste affichée)':'');
}
function seFiltrer(z){
  var q=z.querySelector('.se-q').value.trim().toLowerCase(),niv=z.querySelector('.se-n').value,s=z.querySelector('.se-f'),fil=s?s.value:'',c=z.querySelector('.se-c').checked,n=0;
  z.querySelectorAll('.se-etu').forEach(function(l){
    var coche=l.querySelector('input').checked;
    var ok=c?coche:(l.dataset.q.indexOf(q)>=0&&(!niv||l.dataset.n===niv||l.dataset.s===niv)&&(!fil||l.dataset.f===fil));
    l.hidden=!ok;if(ok)n++;
  });
  z.querySelector('.se-vide').hidden=n>0;
  seCompter(z);
}
function seCocher(z){z.querySelectorAll('.se-etu:not([hidden]) input').forEach(function(c){c.checked=true;});seCompter(z);}
function seAnnuler(z){z.querySelectorAll('.se-etu input').forEach(function(c){c.checked=false;});z.querySelector('.se-c').checked=false;seFiltrer(z);}
document.querySelectorAll('.se-zone').forEach(function(z){
  z.addEventListener('click',function(e){
    var l=e.target.closest('.se-etu');
    if(l&&e.target.tagName!=='INPUT'){var c=l.querySelector('input');c.checked=!c.checked;seCompter(z);}
  });
  seFiltrer(z);
});
/* Tri : clic (ou Entrée) sur le titre d'une colonne. data-v = valeur à comparer si elle diffère du texte affiché. */
document.querySelectorAll('table.tri').forEach(function(t){
  var ths=Array.from(t.querySelectorAll('thead th'));
  ths.forEach(function(th,i){
    if(th.classList.contains('no-tri'))return;
    th.tabIndex=0;
    function trier(){
      var val=function(r){var d=r.cells[i];return d.dataset.v!==undefined?d.dataset.v:d.textContent.trim();};
      var lignes=Array.from(t.tBodies[0].rows).filter(function(r){return r.cells.length===ths.length;});
      var num=lignes.every(function(r){var v=val(r);return v===''||!isNaN(v);});
      var sens=th.dataset.sens?(th.dataset.sens==='asc'?'desc':'asc'):(num&&th.dataset.d!=='asc'?'desc':'asc');
      ths.forEach(function(x){delete x.dataset.sens;x.removeAttribute('aria-sort');});
      th.dataset.sens=sens;th.setAttribute('aria-sort',sens==='asc'?'ascending':'descending');
      lignes.sort(function(a,b){
        var x=val(a),y=val(b);
        if(x===''||y==='')return (x==='')-(y==='');   /* valeurs vides toujours à la fin */
        var d=num?x-y:x.localeCompare(y,'fr',{numeric:true});
        return sens==='asc'?d:-d;
      }).forEach(function(r){t.tBodies[0].appendChild(r);});
      t.dispatchEvent(new Event('trie'));
    }
    th.addEventListener('click',trier);
    th.addEventListener('keydown',function(e){if(e.key==='Enter'){e.preventDefault();trier();}});
  });
});
</script>
HTML;
}
