<?php
/**
 * Menu latéral de l'administrateur — commun à toutes les pages admin.
 * Au départ : Tableau de bord, Statistiques des projets, Projet ▾, Stage ▾, Utilisateurs, Paramètres, Déconnexion.
 * Les détails (rapports, avancement, conventions, jurys…) sortent quand on ouvre « Projet » ou « Stage ».
 * Usage : admin_menu('stages.php', ['projets' => 3, 'stages' => 2, 'users' => 40]);
 */
function admin_menu(string $actif, array $badges = []): void {
    $projet = [
        ['projets.php', 'fa-project-diagram', 'Projets', $badges['projets'] ?? 0],
        ['devlab.php', 'fa-chart-pie', 'Tableau de bord partenariat', 0],
        ['import_projets_groupes.php', 'fa-file-import', 'Importer projets et groupes', 0],
        ['projets_partenariat.php', 'fa-handshake', 'Projets partenariat', 0],
        ['attribuer_projets.php', 'fa-random', 'Attribution des projets', 0],
        ['rapports_projets.php', 'fa-file-alt', 'Rapports projets', 0],
        ['avancement.php', 'fa-clipboard-list', 'Suivi des équipes', 0],
        ['conventions.php', 'fa-file-signature', 'Conventions', 0],
        ['echanges_membres.php', 'fa-people-arrows', 'Échanges et affectations', 0],
        ['jury.php', 'fa-gavel', 'Jury projet', 0],
        ['emploi_du_temps.php', 'fa-calendar-alt', 'Emploi du temps', 0],
        ['notes.php', 'fa-pen', 'Notes', 0],
        ['import_moyennes.php', 'fa-file-import', 'Importer moyennes', 0],
        ['historique_etudiant.php', 'fa-route', 'Historique étudiants', 0],
    ];
    $nb_offres = 0;
    if (function_exists('getDB')) { try { $nb_offres = (int)getDB()->query("SELECT COUNT(*) FROM offres_stage_partenaires WHERE statut = 'acceptee'")->fetchColumn(); } catch (Throwable $e) {} }
    $stage = [
        ['stages.php', 'fa-briefcase', 'Stages', $badges['stages'] ?? 0],
        ['encadrants.php', 'fa-chalkboard-teacher', 'Encadrants', 0],
        ['rapports.php', 'fa-file-alt', 'Rapports de stage', 0],
        ['conventions_stage.php', 'fa-file-contract', 'Conventions stage', 0],
        ['jury_stage.php', 'fa-user-tie', 'Jury stage', 0],
        ['offres_partenaires.php', 'fa-handshake', 'Stages des partenaires', $nb_offres],
    ];
    $groupes = [['projet', 'fa-project-diagram', 'Projet', $projet], ['stage', 'fa-briefcase', 'Stage', $stage]];
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $item = function (array $m, bool $sub) use ($actif, $h) {
        [$href, $ico, $lib, $badge] = $m;
        return '<a href="' . $h($href) . '" class="menu-item' . ($sub ? ' menu-sub' : '') . ($href === $actif ? ' active' : '') . '"><i class="fas ' . $ico . '"></i><span>' . $h($lib) . '</span>'
             . ($badge > 0 ? '<span class="menu-badge">' . (int)$badge . '</span>' : '') . '</a>' . "\n";
    };
    echo '<style>
.menu-group-btn{width:calc(100% - 16px);border:0;background:transparent;font-family:inherit;text-align:left}
.menu-group-btn .chev{margin-left:auto;font-size:11px;transition:transform .2s}
.menu-group.open > .menu-group-btn .chev{transform:rotate(180deg)}
.menu-group.open > .menu-group-btn{color:var(--blue-main);font-weight:600}
.menu-group .menu-subs{display:none}
.menu-group.open .menu-subs{display:block}
.menu-item.menu-sub{margin-left:22px;padding:8px 12px;font-size:13px}
.menu-item.menu-sub i{font-size:12px;width:16px;text-align:center}
.menu-item.menu-sub.active{padding-left:9px}
.menu-group-btn .menu-badge{margin-left:auto}
.menu-group-btn .menu-badge + .chev{margin-left:8px}
.sidebar.collapsed .menu-group-btn .chev, .sidebar.collapsed .menu-group-btn .menu-badge{display:none}
.sidebar.collapsed .menu-item.menu-sub{margin-left:8px}
</style>' . "\n";
    echo '<div class="nav-menu">' . "\n";
    echo $item(['dashboard.php', 'fa-tachometer-alt', 'Tableau de bord', 0], false);
    echo $item(['statistiques.php', 'fa-chart-bar', 'Statistiques des projets', 0], false);
    foreach ($groupes as [$id, $ico, $lib, $liste]) {
        $ouvert = false; $total = 0;
        foreach ($liste as $m) { if ($m[0] === $actif) $ouvert = true; $total += (int)$m[3]; }
        echo '<div class="menu-group' . ($ouvert ? ' open' : '') . '" data-groupe="' . $id . '">'
           . '<button type="button" class="menu-item menu-group-btn" aria-expanded="' . ($ouvert ? 'true' : 'false') . '"><i class="fas ' . $ico . '"></i><span>' . $h($lib) . '</span>'
           . ($total > 0 ? '<span class="menu-badge">' . $total . '</span>' : '') . '<i class="fas fa-chevron-down chev"></i></button>'
           . '<div class="menu-subs">' . "\n";
        foreach ($liste as $m) echo $item($m, true);
        echo '</div></div>' . "\n";
    }
    echo $item(['utilisateurs.php', 'fa-users', 'Utilisateurs', $badges['users'] ?? 0], false);
    echo $item(['etudiants_par_niveau.php', 'fa-layer-group', 'Étudiants par niveau', 0], false);
    echo $item(['passage_semestre.php', 'fa-calendar-check', 'Fin de semestre', 0], false);
    // Demandes de compte (enseignants, entreprises, partenaires) — badge = demandes en attente
    $nb_demandes = 0;
    if (function_exists('getDB')) {
        require_once __DIR__ . '/demandes_compte.php';
        try { $nb_demandes = dc_nb_en_attente(getDB()); } catch (Throwable $e) { $nb_demandes = 0; }
    }
    echo $item(['demandes_compte.php', 'fa-user-plus', 'Demandes de compte', $nb_demandes], false);
    echo $item(['config.php', 'fa-cog', 'Paramètres', 0], false);
    echo $item(['signature.php', 'fa-signature', 'Signature et tampon', 0], false);
    echo '<a href="../logout.php" class="menu-item"><i class="fas fa-sign-out-alt"></i><span>Déconnexion</span></a>' . "\n";
    echo '</div>' . "\n";
    echo '<script>document.querySelectorAll(".menu-group-btn").forEach(function(b){b.addEventListener("click",function(){var g=b.parentNode;var o=g.classList.toggle("open");b.setAttribute("aria-expanded",o?"true":"false");});});</script>' . "\n";
}
