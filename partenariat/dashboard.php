<?php
require_once __DIR__ . '/_layout.php';
$db = part_guard();
$uid = $_SESSION['user_id'];
require_once '../config/messages.php';
msg_traiter_post($db, (int)$uid);

$q = $db->prepare("SELECT statut, COUNT(*) c FROM projets_partenariat WHERE utilisateur_id = ? GROUP BY statut");
$q->execute([$uid]);
$par_statut = array_column($q->fetchAll(), 'c', 'statut');
$total = array_sum($par_statut);

$q = $db->prepare("SELECT COUNT(*) FROM interets_partenariat i JOIN projets_partenariat p ON p.id = i.projet_id WHERE p.utilisateur_id = ? AND i.interet = 'interesse'");
$q->execute([$uid]);
$nb_interesses = (int)$q->fetchColumn();

$q = $db->prepare("SELECT COUNT(*) FROM groupes_partenariat g JOIN projets_partenariat p ON p.id = g.projet_id WHERE p.utilisateur_id = ?");
$q->execute([$uid]);
$nb_groupes = (int)$q->fetchColumn();

part_head('Tableau de bord', 'dashboard.php');
?>
<link rel="stylesheet" href="../assets/dashboard.css">
    <?php echo hero_bloc($_SESSION['user_prenom'] ?? $_SESSION['user_nom'] ?? 'Partenaire', 'partenariat', [['handshake','Partenariat']]);
    $__m = msg_bloc($db, (int)$uid); echo $__m['html']; ?>
    <div class="stat-grid">
      <div class="stat-box"><div class="n"><?= $total ?></div><div class="l">Projets proposés</div></div>
      <div class="stat-box"><div class="n"><?= (int)($par_statut['approuve'] ?? 0) ?></div><div class="l">Publiés aux étudiants</div></div>
      <div class="stat-box"><div class="n"><?= (int)($par_statut['en_attente'] ?? 0) ?></div><div class="l">En attente de validation</div></div>
      <div class="stat-box"><div class="n"><?= $nb_interesses ?></div><div class="l">Invitations acceptées</div></div>
      <div class="stat-box"><div class="n"><?= $nb_groupes ?></div><div class="l">Groupes formés</div></div>
    </div>
    <div class="card">
      <div class="card-header"><span class="card-title">Comment ça marche</span></div>
      <p style="line-height:1.7;">1. Proposez un projet depuis <a href="projets.php">Mes projets</a>.<br>
      2. L'administrateur le valide et le publie aux étudiants qu'il choisit (marqué « Partenariat »).<br>
      3. Des étudiants sont invités ; ils acceptent ou refusent.<br>
      4. L'équipe est créée avec les étudiants qui ont accepté et un encadrant.</p>
    </div>
<script src="../assets/dashboard.js"></script>
<?php part_foot(); ?>
