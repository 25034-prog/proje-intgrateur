<?php
/**
 * Messages de la plateforme + bandeau Bienvenue — commun à tous les rôles.
 *  - msg_traiter_post()  : garder / supprimer / vider (actions msg_*), puis redirection
 *  - msg_bloc()          : carte « Messages de l'administration » (vide si aucun message)
 *  - hero_bloc()         : grand bandeau « Bienvenue »
 */
function msg_traiter_post(PDO $db, int $uid): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
    $act = $_POST['action'] ?? '';
    if (strpos($act, 'msg_') !== 0) return;
    $nid = (int)($_POST['id'] ?? 0);
    if ($act === 'msg_lire_tout') {
        $db->prepare("UPDATE notifications SET lu = 1 WHERE utilisateur_id = ?")->execute([$uid]);
    } elseif ($act === 'msg_garder' && $nid) {
        $db->prepare("UPDATE notifications SET lu = 1 WHERE id = ? AND utilisateur_id = ?")->execute([$nid, $uid]);
    } elseif ($act === 'msg_supprimer' && $nid) {
        $db->prepare("DELETE FROM notifications WHERE id = ? AND utilisateur_id = ?")->execute([$nid, $uid]);
    } elseif ($act === 'msg_vider') {
        $db->prepare("DELETE FROM notifications WHERE utilisateur_id = ?")->execute([$uid]);
    }
    header('Location: ' . basename(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) . '#messages');
    exit;
}

/** @return array{html:string, non_lus:int} */
function msg_bloc(PDO $db, int $uid): array {
    $st = $db->prepare("SELECT id, titre, message, lu, date_creation FROM notifications WHERE utilisateur_id = ? ORDER BY id DESC LIMIT 20");
    $st->execute([$uid]);
    $messages = $st->fetchAll();
    if (!$messages) return ['html' => '', 'non_lus' => 0];
    $non_lus = count(array_filter($messages, fn($m) => !$m['lu']));
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    ob_start(); ?>
    <div class="msg-card" id="messages">
        <div class="msg-head">
            <span class="msg-head-titre"><i class="fas fa-bell" style="color:#7c3aed;"></i> Messages de l'administration
                <?php if ($non_lus > 0): ?><span class="mbadge"><?= $non_lus ?> nouveau(x)</span><?php endif; ?></span>
            <span class="msg-head-actions">
                <?php if ($non_lus > 0): ?>
                <form method="POST"><input type="hidden" name="action" value="msg_lire_tout"><button type="submit" class="mbtn mbtn-green"><i class="fas fa-check-double"></i> Tout garder</button></form>
                <?php endif; ?>
                <form method="POST" data-confirm="Supprimer tous les messages ?"><input type="hidden" name="action" value="msg_vider"><button type="submit" class="mbtn mbtn-trash"><i class="fas fa-trash-alt"></i> Vider la corbeille</button></form>
            </span>
        </div>
        <?php foreach ($messages as $n): ?>
        <div class="msg <?= $n['lu'] ? '' : 'nonlu' ?>">
            <div>
                <div class="msg-titre"><?= (stripos($n['titre'], 'jury') !== false ? '⚖️ ' : '') . $e($n['titre']) ?><?php if (!$n['lu']): ?> <span class="mbadge">Nouveau</span><?php endif; ?></div>
                <div class="msg-texte"><?= $e($n['message']) ?></div>
                <div class="msg-date"><i class="far fa-clock"></i> <?= date('d/m/Y H:i', strtotime($n['date_creation'])) ?></div>
            </div>
            <div class="msg-actions">
                <?php if (!$n['lu']): ?>
                <form method="POST"><input type="hidden" name="action" value="msg_garder"><input type="hidden" name="id" value="<?= (int)$n['id'] ?>"><button type="submit" class="mbtn mbtn-ghost" title="Garder ce message"><i class="fas fa-bookmark"></i> Garder</button></form>
                <?php endif; ?>
                <form method="POST" data-confirm="Supprimer ce message ?"><input type="hidden" name="action" value="msg_supprimer"><input type="hidden" name="id" value="<?= (int)$n['id'] ?>"><button type="submit" class="mbtn mbtn-trash" title="Supprimer ce message"><i class="fas fa-trash-alt"></i></button></form>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php
    return ['html' => ob_get_clean(), 'non_lus' => $non_lus];
}

/** Bandeau « Bienvenue » : $chips = tableau de [icône FontAwesome, texte]. */
function hero_bloc(string $prenom, string $espace, array $chips = []): string {
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    ob_start(); ?>
    <section class="hero" id="hero">
        <span class="hero-blob hero-blob-1"></span>
        <span class="hero-blob hero-blob-2"></span>
        <div class="hero-inner">
            <div class="hero-greet" id="heroGreet">Bienvenue</div>
            <h1 class="hero-title">Bienvenue, <span class="hero-name"><?= $e($prenom) ?></span> <span class="hero-wave">👋</span></h1>
            <p class="hero-sub">Ravi de vous revoir dans votre espace <?= $e($espace) ?> SupNum.</p>
            <div class="hero-chips">
                <?php foreach ($chips as [$ic, $tx]): ?><span class="hero-chip"><i class="fas fa-<?= $e($ic) ?>"></i> <?= $e($tx) ?></span><?php endforeach; ?>
            </div>
            <div class="hero-clock"><i class="far fa-clock"></i> <span id="heroDate"></span> · <span id="heroTime"></span></div>
        </div>
    </section>
    <?php
    return ob_get_clean();
}

/** Carte d'accès rapide. */
function quick_card(string $href, string $icone, string $titre, string $desc, int $badge = 0): string {
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    return '<a class="quick-card" href="' . $e($href) . '">' . ($badge > 0 ? '<span class="quick-badge">' . $badge . '</span>' : '')
        . '<div class="quick-icon"><i class="fas fa-' . $e($icone) . '"></i></div><div class="quick-title">' . $e($titre)
        . '</div><div class="quick-desc">' . $e($desc) . '</div><span class="quick-go">Ouvrir <i class="fas fa-arrow-right"></i></span></a>';
}
