# SupNum GPIS

Gestion des Projets Intégrateurs et des Stages (Institut Supérieur du Numérique).
Application PHP + MySQL.

## Installation locale (WAMP)

Prérequis : WAMP avec PHP 8.2 et MySQL.

1. Télécharger le dépôt (bouton « Code » puis « Download ZIP ») ou le cloner, le placer dans le dossier `www` de WAMP
   et renommer le dossier `SupnumGPIS`.
2. Dans phpMyAdmin, créer une base `supnum_db` (interclassement `utf8mb4_general_ci`).
3. Importer `database/structure.sql` dans cette base (tables vides, sans données).
4. Si besoin, adapter les réglages de la base dans `config/database.php`.
5. Copier `config/smtp.example.php` en `config/smtp.php`.
   Pour envoyer des e-mails, y saisir une adresse Gmail et un mot de passe d'application.
   Le fichier `config/smtp.php` doit exister même si ses champs restent vides : sans lui, certaines pages s'arrêtent.
   Tant que l'adresse et le mot de passe sont vides, les e-mails ne partent pas.
6. Créer un compte administrateur d'essai :
   - générer le mot de passe haché :
     `php -r "echo password_hash('VotreMotDePasse', PASSWORD_DEFAULT);"`
   - dans phpMyAdmin, exécuter (en remplaçant `HACHAGE` par le résultat) :
     ```sql
     INSERT INTO utilisateurs (email, password, nom, prenom, role, is_active)
     VALUES ('admin@exemple.test', 'HACHAGE', 'Admin', 'Essai', 'administrateur', 1);
     ```
7. Ouvrir le dossier du projet dans le navigateur, par exemple `http://localhost/SupnumGPIS/`.

## À ne jamais envoyer sur GitHub

- `config/smtp.php` (mot de passe)
- les sauvegardes de base de données contenant des données
- les fichiers déposés dans `uploads/`

Ils sont exclus par `.gitignore`.
