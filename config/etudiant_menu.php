<?php
/**
 * Menu latéral de l'étudiant — commun à toutes les pages étudiant.
 * Tableau de bord, Projet ▾ (Projets, Projets partenaires, Rapport du projet, Mon équipe, Suivi du projet),
 * Stage ▾ (Stages, Rapport de stage, Convention de stage), Mes notes, Compte.
 * Usage : etudiant_menu('projets.php');
 */
function etudiant_menu(string $actif): void {
    $projet = [
        ['projets.php', 'fa-project-diagram', 'Projets'],
        ['projets_partenariat.php', 'fa-handshake', 'Projets partenaires'],
        ['rapport_projet.php', 'fa-file-alt', 'Rapport du projet'],
        ['equipe.php', 'fa-users', 'Mon équipe'],
        ['suivi.php', 'fa-clipboard-list', 'Suivi du projet'],
    ];
    $stage = [
        ['stages.php', 'fa-briefcase', 'Stages'],
        ['rapport_stage.php', 'fa-file-alt', 'Rapport de stage'],
        ['convention_stage.php', 'fa-file-contract', 'Convention de stage'],
        ['offres_partenaires.php', 'fa-handshake', 'Offres des partenaires'],
    ];
    $groupes = [['projet', 'fa-project-diagram', 'Projet', $projet], ['stage', 'fa-briefcase', 'Stage', $stage]];
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $item = function (array $m, bool $sub) use ($actif, $h) {
        [$href, $ico, $lib] = $m;
        return '<a href="' . $h($href) . '" class="menu-item' . ($sub ? ' menu-sub' : '') . ($href === $actif ? ' active' : '') . '"><i class="fas ' . $ico . '"></i><span>' . $h($lib) . '</span></a>' . "\n";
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
.sidebar.collapsed .menu-group-btn .chev{display:none}
.sidebar.collapsed .menu-item.menu-sub{margin-left:8px}
</style>' . "\n";
    echo '<div class="nav-menu">' . "\n";
    echo $item(['dashboard.php', 'fa-tachometer-alt', 'Tableau de bord'], false);
    foreach ($groupes as [$id, $ico, $lib, $liste]) {
        $ouvert = false;
        foreach ($liste as $m) if ($m[0] === $actif) $ouvert = true;
        echo '<div class="menu-group' . ($ouvert ? ' open' : '') . '" data-groupe="' . $id . '">'
           . '<button type="button" class="menu-item menu-group-btn" aria-expanded="' . ($ouvert ? 'true' : 'false') . '"><i class="fas ' . $ico . '"></i><span>' . $h($lib) . '</span><i class="fas fa-chevron-down chev"></i></button>'
           . '<div class="menu-subs">' . "\n";
        foreach ($liste as $m) echo $item($m, true);
        echo '</div></div>' . "\n";
    }
    echo $item(['mes_notes.php', 'fa-pen', 'Mes notes'], false);
    echo $item(['parcours.php', 'fa-route', 'Mon parcours'], false);
    echo '<div class="s-label">Compte</div>' . "\n";
    echo $item(['signature.php', 'fa-signature', 'Ma signature'], false);
    echo '<a href="../logout.php" class="menu-item"><i class="fas fa-sign-out-alt"></i><span>Déconnexion</span></a>' . "\n";
    echo '</div>' . "\n";
    echo '<script>document.querySelectorAll(".menu-group-btn").forEach(function(b){b.addEventListener("click",function(){var g=b.parentNode;var o=g.classList.toggle("open");b.setAttribute("aria-expanded",o?"true":"false");});});</script>' . "\n";
}
