
/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!50503 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `avancement_projets` (
  `id` int NOT NULL AUTO_INCREMENT,
  `equipe_id` int NOT NULL,
  `enseignant_id` int NOT NULL,
  `taux` tinyint unsigned NOT NULL,
  `etape` varchar(60) DEFAULT NULL,
  `commentaire` text,
  `date_maj` datetime DEFAULT CURRENT_TIMESTAMP,
  `lu_admin` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `idx_equipe` (`equipe_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `candidatures_stage` (
  `id` int NOT NULL AUTO_INCREMENT,
  `stage_id` int NOT NULL,
  `entreprise_id` int NOT NULL,
  `statut` enum('en_attente','acceptee','refusee') DEFAULT 'en_attente',
  `date_candidature` datetime DEFAULT CURRENT_TIMESTAMP,
  `date_reponse` datetime DEFAULT NULL,
  `commentaire` text,
  PRIMARY KEY (`id`),
  KEY `stage_id` (`stage_id`),
  KEY `entreprise_id` (`entreprise_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `categories_projet` (
  `id` int NOT NULL AUTO_INCREMENT,
  `nom` varchar(100) NOT NULL,
  `date_creation` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `nom` (`nom`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `config` (
  `cle` varchar(50) NOT NULL,
  `valeur` text,
  `date_modification` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`cle`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conventions` (
  `id` int NOT NULL AUTO_INCREMENT,
  `projet_partenariat_id` int NOT NULL,
  `statut` enum('en_attente','envoyee','signee','archivee') NOT NULL DEFAULT 'en_attente',
  `duree_semestres` tinyint NOT NULL DEFAULT '1',
  `referent_nom` varchar(150) NOT NULL,
  `referent_email` varchar(150) DEFAULT NULL,
  `referent_tel` varchar(40) DEFAULT NULL,
  `signataire_supnum` varchar(150) NOT NULL,
  `stages` tinyint(1) NOT NULL DEFAULT '1',
  `date_creation` datetime DEFAULT CURRENT_TIMESTAMP,
  `date_envoi` datetime DEFAULT NULL,
  `date_signature` datetime DEFAULT NULL,
  `date_archivage` datetime DEFAULT NULL,
  `fichier_signe` varchar(120) DEFAULT NULL,
  `nom_original` varchar(200) DEFAULT NULL,
  `taille` int DEFAULT NULL,
  `rappel_envoye` tinyint(1) NOT NULL DEFAULT '0',
  `sig_admin_par` varchar(150) DEFAULT NULL,
  `sig_admin_date` datetime DEFAULT NULL,
  `sig_admin_ip` varchar(45) DEFAULT NULL,
  `sig_admin_img` varchar(80) DEFAULT NULL,
  `sig_admin_tampon` varchar(80) DEFAULT NULL,
  `sig_part_par` varchar(150) DEFAULT NULL,
  `sig_part_date` datetime DEFAULT NULL,
  `sig_part_ip` varchar(45) DEFAULT NULL,
  `sig_part_img` varchar(80) DEFAULT NULL,
  `sig_part_tampon` varchar(80) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_projet` (`projet_partenariat_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conventions_stage` (
  `id` int NOT NULL AUTO_INCREMENT,
  `stage_admin_id` int NOT NULL,
  `statut` enum('en_attente','publiee','signee','archivee') NOT NULL DEFAULT 'en_attente',
  `date_debut` date DEFAULT NULL,
  `date_fin` date DEFAULT NULL,
  `sujet` text,
  `tuteur_nom` varchar(150) DEFAULT NULL,
  `tuteur_email` varchar(150) DEFAULT NULL,
  `tuteur_tel` varchar(40) DEFAULT NULL,
  `gratification` varchar(150) NOT NULL DEFAULT 'Aucune',
  `signataire_supnum` varchar(150) NOT NULL,
  `date_creation` datetime DEFAULT CURRENT_TIMESTAMP,
  `date_publication` datetime DEFAULT NULL,
  `date_archivage` datetime DEFAULT NULL,
  `sig_admin_par` varchar(150) DEFAULT NULL,
  `sig_admin_date` datetime DEFAULT NULL,
  `sig_admin_ip` varchar(45) DEFAULT NULL,
  `sig_admin_img` varchar(80) DEFAULT NULL,
  `sig_admin_tampon` varchar(80) DEFAULT NULL,
  `sig_ent_par` varchar(150) DEFAULT NULL,
  `sig_ent_date` datetime DEFAULT NULL,
  `sig_ent_ip` varchar(45) DEFAULT NULL,
  `fichier_signe` varchar(120) DEFAULT NULL,
  `nom_original` varchar(200) DEFAULT NULL,
  `taille` int DEFAULT NULL,
  `date_depot` datetime DEFAULT NULL,
  `sig_ent_img` varchar(80) DEFAULT NULL,
  `sig_ent_tampon` varchar(80) DEFAULT NULL,
  `sig_etu_par` varchar(150) DEFAULT NULL,
  `sig_etu_date` datetime DEFAULT NULL,
  `sig_etu_ip` varchar(45) DEFAULT NULL,
  `sig_etu_img` varchar(80) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stage` (`stage_admin_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `demandes_changement_equipe` (
  `id` int NOT NULL AUTO_INCREMENT,
  `etudiant_id` int NOT NULL,
  `ancienne_equipe_id` int DEFAULT NULL,
  `nouvelle_equipe_id` int NOT NULL,
  `statut` enum('en_attente','acceptee','refusee') DEFAULT 'en_attente',
  `date_demande` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `date_reponse` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `etudiant_id` (`etudiant_id`),
  KEY `ancienne_equipe_id` (`ancienne_equipe_id`),
  KEY `nouvelle_equipe_id` (`nouvelle_equipe_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `demandes_compte` (
  `id` int NOT NULL AUTO_INCREMENT,
  `email` varchar(150) NOT NULL,
  `nom` varchar(100) NOT NULL,
  `prenom` varchar(100) NOT NULL,
  `role` enum('enseignant','entreprise','partenariat') NOT NULL,
  `organisation` varchar(200) DEFAULT NULL,
  `fonction` varchar(150) DEFAULT NULL,
  `telephone` varchar(40) DEFAULT NULL,
  `message` text,
  `mot_de_passe` varchar(255) NOT NULL,
  `statut` enum('en_attente','acceptee','refusee') NOT NULL DEFAULT 'en_attente',
  `motif_refus` varchar(255) DEFAULT NULL,
  `traite_par` int DEFAULT NULL,
  `date_demande` datetime DEFAULT CURRENT_TIMESTAMP,
  `date_traitement` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_statut` (`statut`),
  KEY `idx_email` (`email`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `demandes_echange_membres` (
  `id` int NOT NULL AUTO_INCREMENT,
  `equipe_demandeur_id` int NOT NULL,
  `equipe_receveur_id` int NOT NULL,
  `etudiant_demandeur_id` int NOT NULL,
  `etudiant_receveur_id` int NOT NULL,
  `statut` varchar(20) NOT NULL DEFAULT 'en_attente',
  `date_demande` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `date_reponse` timestamp NULL DEFAULT NULL,
  `date_decision_admin` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `equipe_demandeur_id` (`equipe_demandeur_id`),
  KEY `equipe_receveur_id` (`equipe_receveur_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `demandes_echange_projets` (
  `id` int NOT NULL AUTO_INCREMENT,
  `equipe_demandeur_id` int NOT NULL,
  `equipe_receveur_id` int NOT NULL,
  `projet_demandeur_id` int NOT NULL,
  `projet_receveur_id` int NOT NULL,
  `statut` enum('en_attente','acceptee','refusee') DEFAULT 'en_attente',
  `date_demande` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `date_reponse` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `equipe_demandeur_id` (`equipe_demandeur_id`),
  KEY `equipe_receveur_id` (`equipe_receveur_id`),
  KEY `projet_demandeur_id` (`projet_demandeur_id`),
  KEY `projet_receveur_id` (`projet_receveur_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `demandes_encadrement` (
  `id` int NOT NULL AUTO_INCREMENT,
  `stage_admin_id` int NOT NULL,
  `enseignant_id` int NOT NULL,
  `statut` enum('en_attente','acceptee','refusee') DEFAULT 'en_attente',
  `date_demande` datetime DEFAULT CURRENT_TIMESTAMP,
  `date_reponse` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `stage_admin_id` (`stage_admin_id`),
  KEY `enseignant_id` (`enseignant_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `demandes_integration_equipe` (
  `id` int NOT NULL AUTO_INCREMENT,
  `equipe_id` int NOT NULL,
  `expediteur_id` int NOT NULL,
  `destinataire_id` int NOT NULL,
  `statut` enum('en_attente','acceptee','refusee') DEFAULT 'en_attente',
  `date_demande` datetime DEFAULT CURRENT_TIMESTAMP,
  `date_reponse` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `equipe_id` (`equipe_id`),
  KEY `expediteur_id` (`expediteur_id`),
  KEY `destinataire_id` (`destinataire_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `demandes_modification_projet` (
  `id` int NOT NULL AUTO_INCREMENT,
  `equipe_id` int NOT NULL,
  `ancien_projet_id` int DEFAULT NULL,
  `nouveau_projet_id` int NOT NULL,
  `statut` enum('en_attente','acceptee','refusee') DEFAULT 'en_attente',
  `date_demande` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `date_reponse` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `equipe_id` (`equipe_id`),
  KEY `ancien_projet_id` (`ancien_projet_id`),
  KEY `nouveau_projet_id` (`nouveau_projet_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `demandes_projet` (
  `id` int NOT NULL AUTO_INCREMENT,
  `projet_id` int NOT NULL,
  `etudiant_id` int DEFAULT NULL,
  `equipe_id` int DEFAULT NULL,
  `statut` enum('en_attente','acceptee','refusee') DEFAULT 'en_attente',
  `motivation` text,
  `date_demande` datetime DEFAULT CURRENT_TIMESTAMP,
  `date_reponse` datetime DEFAULT NULL,
  `priorite` int DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_demande` (`projet_id`,`etudiant_id`),
  KEY `etudiant_id` (`etudiant_id`),
  KEY `fk_demande_equipe` (`equipe_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `destinataires_partenariat` (
  `id` int NOT NULL AUTO_INCREMENT,
  `projet_id` int NOT NULL,
  `etudiant_id` int NOT NULL,
  `date_invitation` datetime DEFAULT NULL,
  `date_relance` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_projet_etudiant` (`projet_id`,`etudiant_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `documents` (
  `id` int NOT NULL AUTO_INCREMENT,
  `utilisateur_id` int NOT NULL,
  `projet_id` int DEFAULT NULL,
  `nom` varchar(255) NOT NULL,
  `type` enum('rapport','presentation','cahier_charges','convention','autre') NOT NULL,
  `chemin` varchar(255) NOT NULL,
  `taille` bigint DEFAULT NULL,
  `date_upload` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `utilisateur_id` (`utilisateur_id`),
  KEY `projet_id` (`projet_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `donnees_partenariat` (
  `id` int NOT NULL AUTO_INCREMENT,
  `projet_id` int NOT NULL,
  `fichier` varchar(120) NOT NULL,
  `nom_original` varchar(200) NOT NULL,
  `taille` int NOT NULL DEFAULT '0',
  `depose_par` int NOT NULL,
  `date_depot` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_projet` (`projet_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `donnees_partenariat_notifs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `projet_id` int NOT NULL,
  `etudiant_id` int NOT NULL,
  `date_notif` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_proj_etu` (`projet_id`,`etudiant_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `enseignants` (
  `id` int NOT NULL AUTO_INCREMENT,
  `utilisateur_id` int NOT NULL,
  `specialite` varchar(100) DEFAULT NULL,
  `grade` varchar(50) DEFAULT NULL,
  `departement` varchar(100) DEFAULT NULL,
  `bureau` varchar(50) DEFAULT NULL,
  `disponibilite` tinyint(1) DEFAULT '1',
  PRIMARY KEY (`id`),
  KEY `utilisateur_id` (`utilisateur_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `entreprises` (
  `id` int NOT NULL AUTO_INCREMENT,
  `utilisateur_id` int NOT NULL,
  `nom_entreprise` varchar(200) NOT NULL,
  `domaine` varchar(100) DEFAULT NULL,
  `adresse` text,
  `responsable` varchar(100) DEFAULT NULL,
  `telephone` varchar(20) DEFAULT NULL,
  `email` varchar(100) DEFAULT NULL,
  `site_web` varchar(255) DEFAULT NULL,
  `description` text,
  `is_active` tinyint(1) DEFAULT '1',
  `date_creation` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `utilisateur_id` (`utilisateur_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `equipes` (
  `id` int NOT NULL AUTO_INCREMENT,
  `nom` varchar(100) NOT NULL,
  `projet_id` int DEFAULT NULL,
  `chef_equipe_id` int DEFAULT NULL,
  `date_creation` datetime DEFAULT CURRENT_TIMESTAMP,
  `statut` enum('en_attente','soumise','validee','terminee') NOT NULL DEFAULT 'en_attente',
  `note` decimal(4,2) DEFAULT NULL,
  `chef_id` int DEFAULT NULL,
  `archivee` tinyint(1) NOT NULL DEFAULT '0',
  `semestre_archive` varchar(40) DEFAULT NULL,
  `date_archivage` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `projet_id` (`projet_id`),
  KEY `chef_equipe_id` (`chef_equipe_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `etudiants` (
  `id` int NOT NULL AUTO_INCREMENT,
  `utilisateur_id` int NOT NULL,
  `matricule` varchar(20) NOT NULL,
  `filiere` enum('DSI','RSS','DWM','IDS','ISCA') NOT NULL,
  `niveau` varchar(10) NOT NULL DEFAULT 'S1',
  `type_stage` enum('S4','S6') DEFAULT 'S4',
  `categorie` enum('Normal','Rattrapage') DEFAULT 'Normal',
  `date_naissance` date DEFAULT NULL,
  `adresse_domicile` text,
  `moyenne` decimal(4,2) DEFAULT '0.00',
  `moyenne_bac` decimal(5,2) DEFAULT '0.00',
  `moyenne_niveau` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `matricule` (`matricule`),
  KEY `utilisateur_id` (`utilisateur_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `etudiants_niveaux` (
  `id` int NOT NULL AUTO_INCREMENT,
  `etudiant_id` int NOT NULL,
  `ancien_niveau` varchar(10) DEFAULT NULL,
  `nouveau_niveau` varchar(10) NOT NULL,
  `source` varchar(60) DEFAULT NULL,
  `date_changement` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_etu` (`etudiant_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `groupes_partenariat` (
  `id` int NOT NULL AUTO_INCREMENT,
  `projet_id` int NOT NULL,
  `nom` varchar(100) NOT NULL,
  `date_creation` datetime DEFAULT CURRENT_TIMESTAMP,
  `enseignant_id` int DEFAULT NULL,
  `date_encadrant` datetime DEFAULT NULL,
  `date_cloture` datetime DEFAULT NULL,
  `cloture_par` int DEFAULT NULL,
  `bilan` text,
  PRIMARY KEY (`id`),
  KEY `projet_id` (`projet_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `groupes_partenariat_membres` (
  `id` int NOT NULL AUTO_INCREMENT,
  `groupe_id` int NOT NULL,
  `etudiant_id` int NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_groupe_etudiant` (`groupe_id`,`etudiant_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `historique_changements_projets` (
  `id` int NOT NULL AUTO_INCREMENT,
  `equipe_id` int NOT NULL,
  `ancien_projet_id` int DEFAULT NULL,
  `nouveau_projet_id` int NOT NULL,
  `effectue_par` varchar(50) NOT NULL,
  `utilisateur_id` int DEFAULT NULL,
  `date_changement` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `equipe_id` (`equipe_id`),
  KEY `ancien_projet_id` (`ancien_projet_id`),
  KEY `nouveau_projet_id` (`nouveau_projet_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `historique_connexions` (
  `id` int NOT NULL AUTO_INCREMENT,
  `utilisateur_id` int NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text,
  `date_connexion` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `utilisateur_id` (`utilisateur_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `interets_partenariat` (
  `id` int NOT NULL AUTO_INCREMENT,
  `projet_id` int NOT NULL,
  `etudiant_id` int NOT NULL,
  `interet` enum('interesse','pas_interesse') NOT NULL,
  `date_reponse` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_projet_etudiant` (`projet_id`,`etudiant_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `invitations_equipe_etudiant` (
  `id` int NOT NULL AUTO_INCREMENT,
  `equipe_id` int NOT NULL,
  `expediteur_id` int NOT NULL,
  `destinataire_id` int NOT NULL,
  `message` text,
  `statut` enum('en_attente','acceptee','refusee') DEFAULT 'en_attente',
  `date_invitation` datetime DEFAULT CURRENT_TIMESTAMP,
  `date_reponse` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_invitation` (`equipe_id`,`destinataire_id`,`statut`),
  KEY `expediteur_id` (`expediteur_id`),
  KEY `destinataire_id` (`destinataire_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `journal_partenariat` (
  `id` int NOT NULL AUTO_INCREMENT,
  `projet_id` int NOT NULL,
  `date_echange` date NOT NULL,
  `type` varchar(20) NOT NULL,
  `resume` text NOT NULL,
  `participants` varchar(250) DEFAULT NULL,
  `auteur_id` int DEFAULT NULL,
  `auteur_nom` varchar(150) NOT NULL,
  `date_saisie` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_projet` (`projet_id`,`date_echange`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `jury_groupes` (
  `id` int NOT NULL AUTO_INCREMENT,
  `enseignant_id` int NOT NULL,
  `equipe_id` int NOT NULL,
  `date_attribution` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_jury_groupe` (`enseignant_id`,`equipe_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `jury_membres` (
  `id` int NOT NULL AUTO_INCREMENT,
  `enseignant_id` int NOT NULL,
  `date_debut` datetime NOT NULL,
  `date_fin` datetime NOT NULL,
  `nomme_par` int DEFAULT NULL,
  `date_nomination` datetime DEFAULT CURRENT_TIMESTAMP,
  `notif_fin` tinyint(1) NOT NULL DEFAULT '0',
  `communaute_id` int DEFAULT NULL,
  `salle` varchar(60) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `enseignant_id` (`enseignant_id`),
  KEY `periode` (`date_debut`,`date_fin`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `jury_stage_membres` (
  `id` int NOT NULL AUTO_INCREMENT,
  `communaute_id` int NOT NULL,
  `type_stage` enum('S4','S6') NOT NULL,
  `enseignant_id` int NOT NULL,
  `date_debut` datetime NOT NULL,
  `date_fin` datetime NOT NULL,
  `nomme_par` int DEFAULT NULL,
  `date_nomination` datetime DEFAULT CURRENT_TIMESTAMP,
  `notif_fin` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `idx_ens` (`enseignant_id`),
  KEY `idx_comm` (`communaute_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `jury_stage_stages` (
  `id` int NOT NULL AUTO_INCREMENT,
  `communaute_id` int NOT NULL,
  `stage_admin_id` int NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cs` (`communaute_id`,`stage_admin_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `liens_partenariat` (
  `id` int NOT NULL AUTO_INCREMENT,
  `projet_id` int NOT NULL,
  `titre` varchar(150) NOT NULL,
  `url` varchar(500) NOT NULL,
  `ajoute_par` int NOT NULL,
  `date_ajout` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_projet` (`projet_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mail_file` (
  `id` int NOT NULL AUTO_INCREMENT,
  `notification_id` int DEFAULT NULL,
  `destinataire` varchar(150) NOT NULL,
  `sujet` varchar(255) NOT NULL,
  `corps` text NOT NULL,
  `statut` varchar(10) NOT NULL DEFAULT 'attente',
  `essais` tinyint NOT NULL DEFAULT '0',
  `erreur` varchar(255) DEFAULT NULL,
  `date_creation` datetime DEFAULT CURRENT_TIMESTAMP,
  `date_envoi` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_notif` (`notification_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `membres_equipe` (
  `id` int NOT NULL AUTO_INCREMENT,
  `equipe_id` int NOT NULL,
  `etudiant_id` int NOT NULL,
  `date_ajout` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_membre` (`equipe_id`,`etudiant_id`),
  KEY `etudiant_id` (`etudiant_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `messages` (
  `id` int NOT NULL AUTO_INCREMENT,
  `expediteur_id` int NOT NULL,
  `destinataire_id` int NOT NULL,
  `contenu` text NOT NULL,
  `lu` tinyint(1) DEFAULT '0',
  `date_envoi` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `expediteur_id` (`expediteur_id`),
  KEY `destinataire_id` (`destinataire_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `notes_groupes` (
  `id` int NOT NULL AUTO_INCREMENT,
  `equipe_id` int NOT NULL,
  `projet_id` int NOT NULL,
  `note1` decimal(5,2) DEFAULT NULL,
  `note2` decimal(5,2) DEFAULT NULL,
  `enseignant_id` int NOT NULL,
  `statut` enum('soumis','publie') DEFAULT 'soumis',
  `date_saisie` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `date_soumission` timestamp NULL DEFAULT NULL,
  `date_publication` timestamp NULL DEFAULT NULL,
  `note3` decimal(5,2) DEFAULT NULL COMMENT 'Présentation /3',
  `note4` decimal(5,2) DEFAULT NULL COMMENT 'Rapport /3',
  PRIMARY KEY (`id`),
  KEY `equipe_id` (`equipe_id`),
  KEY `projet_id` (`projet_id`),
  KEY `enseignant_id` (`enseignant_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `notes_individuelles` (
  `id` int NOT NULL AUTO_INCREMENT,
  `equipe_id` int NOT NULL,
  `etudiant_id` int NOT NULL,
  `enseignant_id` int NOT NULL,
  `projet_id` int NOT NULL,
  `note1` decimal(5,2) DEFAULT NULL COMMENT 'Implémentation /10',
  `note2` decimal(5,2) DEFAULT NULL COMMENT 'Présentation /3',
  `note3` decimal(5,2) DEFAULT NULL COMMENT 'Réponses /3',
  `note4` decimal(5,2) DEFAULT NULL COMMENT 'Rapport /4',
  `statut` enum('brouillon','soumis','publie') DEFAULT 'brouillon',
  `date_soumission` datetime DEFAULT NULL,
  `date_publication` datetime DEFAULT NULL,
  `note_globale` decimal(5,2) DEFAULT NULL COMMENT 'Note individuelle sur 20 (pour cas particuliers)',
  PRIMARY KEY (`id`),
  KEY `equipe_id` (`equipe_id`),
  KEY `etudiant_id` (`etudiant_id`),
  KEY `enseignant_id` (`enseignant_id`),
  KEY `projet_id` (`projet_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `notes_jury_stage` (
  `id` int NOT NULL AUTO_INCREMENT,
  `stage_admin_id` int NOT NULL,
  `enseignant_id` int NOT NULL,
  `note` decimal(4,2) DEFAULT NULL,
  `commentaire` text,
  `statut` enum('brouillon','soumis') NOT NULL DEFAULT 'brouillon',
  `date_saisie` datetime DEFAULT CURRENT_TIMESTAMP,
  `date_soumission` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_note` (`stage_admin_id`,`enseignant_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `notes_stage` (
  `id` int NOT NULL AUTO_INCREMENT,
  `stage_admin_id` int DEFAULT NULL,
  `type` varchar(20) NOT NULL COMMENT 'enseignant ou entreprise',
  `note` decimal(4,2) DEFAULT NULL,
  `commentaire` text,
  `date_ajout` datetime DEFAULT CURRENT_TIMESTAMP,
  `stage_hors_admin_id` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `stage_admin_id` (`stage_admin_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `notifications` (
  `id` int NOT NULL AUTO_INCREMENT,
  `utilisateur_id` int NOT NULL,
  `type` enum('projet','stage','equipe','soutenance','general') NOT NULL,
  `titre` varchar(255) NOT NULL,
  `message` text NOT NULL,
  `lu` tinyint(1) DEFAULT '0',
  `date_creation` datetime DEFAULT CURRENT_TIMESTAMP,
  `lien` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `utilisateur_id` (`utilisateur_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `offres_stage_partenaires` (
  `id` int NOT NULL AUTO_INCREMENT,
  `projet_id` int NOT NULL,
  `groupe_id` int NOT NULL,
  `etudiant_id` int NOT NULL,
  `partenaire_uid` int NOT NULL,
  `sujet` text NOT NULL,
  `date_debut` date DEFAULT NULL,
  `date_fin` date DEFAULT NULL,
  `statut` varchar(20) NOT NULL DEFAULT 'proposee',
  `motif` varchar(255) DEFAULT NULL,
  `stage_admin_id` int DEFAULT NULL,
  `date_offre` datetime DEFAULT CURRENT_TIMESTAMP,
  `date_reponse` datetime DEFAULT NULL,
  `date_validation` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_etu` (`etudiant_id`),
  KEY `idx_proj` (`projet_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `preferences` (
  `id` int NOT NULL AUTO_INCREMENT,
  `utilisateur_id` int NOT NULL,
  `theme` enum('light','dark') DEFAULT 'light',
  `notification_email` tinyint(1) DEFAULT '1',
  PRIMARY KEY (`id`),
  KEY `utilisateur_id` (`utilisateur_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `projets` (
  `id` int NOT NULL AUTO_INCREMENT,
  `enseignant_id` int NOT NULL,
  `titre` varchar(255) NOT NULL,
  `description` text NOT NULL,
  `domaine` varchar(100) DEFAULT NULL,
  `statut` enum('en_attente','approuve','rejete','termine') DEFAULT 'en_attente',
  `date_proposition` datetime DEFAULT CURRENT_TIMESTAMP,
  `date_approbation` datetime DEFAULT NULL,
  `date_debut` date DEFAULT NULL,
  `date_fin` date DEFAULT NULL,
  `fichier_presentation` varchar(255) DEFAULT NULL,
  `categorie_id` int DEFAULT NULL,
  `niveau` varchar(10) NOT NULL DEFAULT 'S2',
  `numero` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `enseignant_id` (`enseignant_id`),
  KEY `categorie_id` (`categorie_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `projets_co_encadrants` (
  `projet_id` int NOT NULL,
  `enseignant_id` int NOT NULL,
  `date_ajout` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`projet_id`,`enseignant_id`),
  KEY `idx_enseignant` (`enseignant_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `projets_partenariat` (
  `id` int NOT NULL AUTO_INCREMENT,
  `utilisateur_id` int NOT NULL,
  `organisation` varchar(200) DEFAULT NULL,
  `titre` varchar(255) NOT NULL,
  `description` text NOT NULL,
  `besoin_metier` text,
  `donnees_disponibles` text,
  `confidentialite` varchar(20) DEFAULT NULL,
  `conditions_donnees` text,
  `date_acces_donnees` date DEFAULT NULL,
  `domaine` varchar(100) DEFAULT NULL,
  `niveau` varchar(10) NOT NULL DEFAULT 'S2',
  `statut` enum('en_attente','approuve','rejete','termine') NOT NULL DEFAULT 'en_attente',
  `date_proposition` datetime DEFAULT CURRENT_TIMESTAMP,
  `date_approbation` datetime DEFAULT NULL,
  `faisabilite` varchar(20) DEFAULT NULL,
  `maturite` tinyint DEFAULT NULL,
  `dispo_donnees` varchar(20) DEFAULT NULL,
  `nb_requis` tinyint DEFAULT NULL,
  `niveaux_cibles` varchar(40) DEFAULT NULL,
  `duree_semestres` tinyint DEFAULT NULL,
  `periode` varchar(10) DEFAULT NULL,
  `decision` varchar(10) DEFAULT NULL,
  `decision_motif` text,
  `date_evaluation` datetime DEFAULT NULL,
  `evalue_par` int DEFAULT NULL,
  `type_partenariat` varchar(10) DEFAULT NULL,
  `reference` varchar(120) DEFAULT NULL,
  `contact_nom` varchar(150) DEFAULT NULL,
  `contact_fonction` varchar(150) DEFAULT NULL,
  `contact_email` varchar(150) DEFAULT NULL,
  `contact_tel` varchar(40) DEFAULT NULL,
  `contact_autre` varchar(200) DEFAULT NULL,
  `date_debut` date DEFAULT NULL,
  `date_fin` date DEFAULT NULL,
  `rappel_fin` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `utilisateur_id` (`utilisateur_id`),
  KEY `statut` (`statut`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `publications_stages` (
  `id` int NOT NULL AUTO_INCREMENT,
  `stage_hors_admin_id` int NOT NULL,
  `entreprise_id` int NOT NULL,
  `date_publication` datetime DEFAULT CURRENT_TIMESTAMP,
  `statut` enum('publie','archive') DEFAULT 'publie',
  PRIMARY KEY (`id`),
  KEY `stage_hors_admin_id` (`stage_hors_admin_id`),
  KEY `entreprise_id` (`entreprise_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `rapports_projet` (
  `id` int NOT NULL AUTO_INCREMENT,
  `equipe_id` int NOT NULL,
  `projet_id` int DEFAULT NULL,
  `depose_par` int NOT NULL,
  `fichier` varchar(255) NOT NULL,
  `nom_original` varchar(255) NOT NULL,
  `taille` int NOT NULL DEFAULT '0',
  `commentaire` text,
  `date_depot` datetime DEFAULT CURRENT_TIMESTAMP,
  `lu_admin` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_equipe` (`equipe_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `rapports_stage` (
  `id` int NOT NULL AUTO_INCREMENT,
  `etudiant_id` int NOT NULL,
  `stage_admin_id` int DEFAULT NULL,
  `stage_hors_admin_id` int DEFAULT NULL,
  `fichier` varchar(255) NOT NULL,
  `contenu` text,
  `commentaire` text,
  `statut` enum('en_attente','note','imprime') DEFAULT 'en_attente',
  `date_depot` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `date_echeance` date DEFAULT NULL,
  `paye` tinyint(1) DEFAULT '0',
  `montant` decimal(10,2) DEFAULT NULL,
  `note_technique` decimal(4,1) DEFAULT NULL,
  `note_comportement` decimal(4,1) DEFAULT NULL,
  `appreciation` text,
  `nom_original` varchar(255) DEFAULT NULL,
  `taille` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `etudiant_id` (`etudiant_id`),
  KEY `stage_admin_id` (`stage_admin_id`),
  KEY `stage_hors_admin_id` (`stage_hors_admin_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `soutenance_creneaux` (
  `id` int NOT NULL AUTO_INCREMENT,
  `equipe_id` int NOT NULL,
  `communaute_id` int NOT NULL,
  `debut` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_equipe` (`equipe_id`),
  UNIQUE KEY `uq_creneau` (`communaute_id`,`debut`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `soutenance_exclusions` (
  `id` int NOT NULL AUTO_INCREMENT,
  `equipe_id` int NOT NULL,
  `etudiant_id` int NOT NULL,
  `exclu_par` int DEFAULT NULL,
  `motif` varchar(255) DEFAULT NULL,
  `date_exclusion` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_exclusion` (`equipe_id`,`etudiant_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `soutenance_pret` (
  `id` int NOT NULL AUTO_INCREMENT,
  `equipe_id` int NOT NULL,
  `enseignant_id` int NOT NULL,
  `date_declaration` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pret` (`equipe_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `soutenances` (
  `id` int NOT NULL AUTO_INCREMENT,
  `projet_id` int NOT NULL,
  `equipe_id` int DEFAULT NULL,
  `date_soutenance` datetime NOT NULL,
  `salle` varchar(50) DEFAULT NULL,
  `jury` text,
  `note` decimal(4,2) DEFAULT NULL,
  `observation` text,
  `statut` enum('planifiee','terminee','reportee') DEFAULT 'planifiee',
  PRIMARY KEY (`id`),
  KEY `projet_id` (`projet_id`),
  KEY `equipe_id` (`equipe_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `stages_admin` (
  `id` int NOT NULL AUTO_INCREMENT,
  `etudiant_id` int NOT NULL,
  `entreprise_id` int DEFAULT NULL,
  `type_stage` enum('S4','S6') NOT NULL,
  `statut` enum('en_attente','valide','rejete') DEFAULT 'en_attente',
  `date_debut` date DEFAULT NULL,
  `date_fin` date DEFAULT NULL,
  `description` text,
  `enseignant_id` int DEFAULT NULL,
  `matricule` varchar(50) DEFAULT NULL,
  `note_moyenne` decimal(5,2) DEFAULT NULL,
  `notes_publication` tinyint(1) DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `etudiant_id` (`etudiant_id`),
  KEY `entreprise_id` (`entreprise_id`),
  KEY `enseignant_id` (`enseignant_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `stages_hors_admin` (
  `id` int NOT NULL AUTO_INCREMENT,
  `etudiant_id` int NOT NULL,
  `entreprise_nom` varchar(200) NOT NULL,
  `type_stage` enum('S4','S6') NOT NULL,
  `date_debut` date DEFAULT NULL,
  `date_fin` date DEFAULT NULL,
  `description` text,
  `cv_url` varchar(255) DEFAULT NULL,
  `date_demande` datetime DEFAULT CURRENT_TIMESTAMP,
  `matricule` varchar(5) DEFAULT NULL,
  `entreprise_id` int DEFAULT NULL,
  `type_demande` enum('recherche','trouve') DEFAULT 'recherche',
  `statut` varchar(50) DEFAULT 'en_attente',
  `est_rattrapage` tinyint(1) DEFAULT '0',
  `note_moyenne` decimal(5,2) DEFAULT NULL,
  `stage_admin_id` int DEFAULT NULL,
  `notes_publication` tinyint(1) DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `etudiant_id` (`etudiant_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suivi_alertes` (
  `id` int NOT NULL AUTO_INCREMENT,
  `type_equipe` varchar(10) NOT NULL,
  `equipe_id` int NOT NULL,
  `motif` varchar(30) NOT NULL,
  `date_alerte` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_eq` (`type_equipe`,`equipe_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suivi_fiches` (
  `id` int NOT NULL AUTO_INCREMENT,
  `type_equipe` varchar(10) NOT NULL,
  `equipe_id` int NOT NULL,
  `auteur_id` int DEFAULT NULL,
  `date_reunion` date NOT NULL,
  `participants` varchar(255) DEFAULT NULL,
  `avancees` text NOT NULL,
  `difficultes` text,
  `decisions` text,
  `prochaines_etapes` text,
  `taux` tinyint unsigned NOT NULL DEFAULT '0',
  `etape` varchar(80) DEFAULT NULL,
  `bloque` tinyint(1) NOT NULL DEFAULT '0',
  `lu_admin` tinyint(1) NOT NULL DEFAULT '0',
  `date_creation` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_eq` (`type_equipe`,`equipe_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suivi_jalons` (
  `id` int NOT NULL AUTO_INCREMENT,
  `type_equipe` varchar(10) NOT NULL,
  `equipe_id` int NOT NULL,
  `titre` varchar(150) NOT NULL,
  `description` text,
  `date_cible` date NOT NULL,
  `atteint` tinyint(1) NOT NULL DEFAULT '0',
  `date_atteint` datetime DEFAULT NULL,
  `alerte_envoyee` tinyint(1) NOT NULL DEFAULT '0',
  `cree_par` int DEFAULT NULL,
  `date_creation` datetime DEFAULT CURRENT_TIMESTAMP,
  `rappel_envoye` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `idx_eq` (`type_equipe`,`equipe_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suivi_livrables` (
  `id` int NOT NULL AUTO_INCREMENT,
  `type_equipe` varchar(10) NOT NULL,
  `equipe_id` int NOT NULL,
  `jalon_id` int DEFAULT NULL,
  `titre` varchar(150) NOT NULL,
  `commentaire` text,
  `fichier` varchar(120) NOT NULL,
  `nom_original` varchar(200) NOT NULL,
  `taille` int NOT NULL DEFAULT '0',
  `depose_par` int NOT NULL,
  `date_depot` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_eq` (`type_equipe`,`equipe_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suivi_messages` (
  `id` int NOT NULL AUTO_INCREMENT,
  `type_equipe` varchar(10) NOT NULL,
  `equipe_id` int NOT NULL,
  `auteur_id` int NOT NULL,
  `message` text NOT NULL,
  `date_envoi` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_eq` (`type_equipe`,`equipe_id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suivi_reunions` (
  `id` int NOT NULL AUTO_INCREMENT,
  `type_equipe` varchar(10) NOT NULL,
  `equipe_id` int NOT NULL,
  `date_heure` datetime NOT NULL,
  `lieu` varchar(150) DEFAULT NULL,
  `objet` varchar(255) DEFAULT NULL,
  `rappel_envoye` tinyint(1) NOT NULL DEFAULT '0',
  `cree_par` int DEFAULT NULL,
  `date_creation` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_eq` (`type_equipe`,`equipe_id`),
  KEY `idx_date` (`date_heure`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `utilisateurs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `email` varchar(100) NOT NULL,
  `password` varchar(255) NOT NULL,
  `nom` varchar(100) NOT NULL,
  `prenom` varchar(100) NOT NULL,
  `role` enum('administrateur','enseignant','etudiant','entreprise','partenariat','direction') NOT NULL,
  `photo` varchar(255) DEFAULT 'default.png',
  `telephone` varchar(20) DEFAULT NULL,
  `adresse` text,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `date_creation` datetime DEFAULT CURRENT_TIMESTAMP,
  `date_modification` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

