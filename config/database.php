<?php
// ============================================================
// config/database.php - Connexion à la base de données
// ============================================================

// Heure de la Mauritanie pour toutes les dates de la plateforme (rappels, périodes, échéances)
date_default_timezone_set('Africa/Nouakchott');

// Déconnexion automatique après 30 minutes sans activité (utile sur un ordinateur partagé).
// La page qui suit voit une session vide et renvoie d'elle-même vers la connexion.
const SESSION_INACTIVITE_MAX = 30 * 60;   // en secondes
if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['user_id'])) {
    if (isset($_SESSION['derniere_activite']) && time() - $_SESSION['derniere_activite'] > SESSION_INACTIVITE_MAX) {
        $_SESSION = [];
        session_regenerate_id(true);               // l'ancienne session est détruite
        $_SESSION['session_expiree'] = true;       // pour l'expliquer sur la page de connexion
    } else {
        $_SESSION['derniere_activite'] = time();
    }
}

class Database {
    private static $instance = null;
    private $connection = null;
    
    private $host = 'localhost';
    private $dbname = 'supnum_db';
    private $username = 'root';
    private $password = '';
    
    private function __construct() {
        try {
            $this->connection = new PDO(
                "mysql:host={$this->host};dbname={$this->dbname};charset=utf8mb4",
                $this->username,
                $this->password,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false
                ]
            );
        } catch (PDOException $e) {
            error_log("SupNum - connexion BD : " . $e->getMessage());
            http_response_code(503);
            die("La plateforme est momentanément indisponible. Réessayez dans quelques minutes.");
        }
        try { $this->connection->exec("SET time_zone = '+00:00'"); } catch (Exception $e) {}   // même heure que PHP (Nouakchott = UTC)
        $this->miseANiveau();
    }

    /**
     * Mise à niveau automatique de la base (sans risque, une seule fois) :
     * archivage des équipes par semestre -> un étudiant peut avoir une nouvelle équipe
     * chaque semestre, et ses anciennes équipes / notes restent dans son historique.
     */
    private function miseANiveau(): void {
        try {
            if (!$this->connection->query("SHOW COLUMNS FROM equipes LIKE 'archivee'")->fetch()) {
                $this->connection->exec("ALTER TABLE equipes
                    ADD COLUMN archivee TINYINT(1) NOT NULL DEFAULT 0,
                    ADD COLUMN semestre_archive VARCHAR(40) NULL,
                    ADD COLUMN date_archivage DATETIME NULL");
            }
        } catch (Exception $e) { /* table absente : rien à faire */ }
    }
    
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    public function getConnection() {
        return $this->connection;
    }
    
    public function prepare($sql) {
        return $this->connection->prepare($sql);
    }
    
    public function query($sql) {
        return $this->connection->query($sql);
    }
    
    public function lastInsertId() {
        return $this->connection->lastInsertId();
    }
    
    public function beginTransaction() {
        return $this->connection->beginTransaction();
    }
    
    public function commit() {
        return $this->connection->commit();
    }
    
    public function rollback() {
        return $this->connection->rollback();
    }
}

function getDB() {
    return Database::getInstance()->getConnection();
}

/**
 * Message d'erreur à afficher à l'utilisateur.
 * - Erreur de base de données (technique) : message simple, le détail va dans le journal du serveur.
 * - Autre erreur (message écrit exprès pour l'utilisateur, ex. « Le nom de l'entreprise est obligatoire ») : affichée telle quelle.
 */
function msg_erreur(Throwable $e): string {
    if ($e instanceof PDOException) {
        error_log('SupNum - ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
        return "Une erreur technique est survenue. Réessayez ou contactez l'administration.";
    }
    return $e->getMessage();
}
