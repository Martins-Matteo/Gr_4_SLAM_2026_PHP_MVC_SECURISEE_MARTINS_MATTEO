<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Commande a lancer une seule fois apres l'installation de la base :
 *     php spark gsb:hacher-mdp
 *
 * SECURITE (hachage) : remplace chaque mot de passe encore stocke en clair
 * par son empreinte bcrypt (password_hash). Un mot de passe deja hache n'est
 * pas modifie, la commande peut donc etre relancee sans risque.
 */
class HacherMotsDePasse extends BaseCommand
{
    protected $group       = 'GSB';
    protected $name        = 'gsb:hacher-mdp';
    protected $description = 'Hache (bcrypt) les mots de passe encore stockes en clair.';

    public function run(array $params)
    {
        // connexion « admin » : seul ce compte MySQL peut modifier les tables des utilisateurs
        $db    = db_connect('admin');
        $total = 0;

        foreach (['Visiteur', 'Comptable', 'Administrateur'] as $table) {
            $comptes = $db->query('SELECT id, mdp FROM ' . $table)->getResultArray();

            foreach ($comptes as $compte) {
                // password_get_info() reconnait une empreinte password_hash() ; sinon c'est du texte en clair
                if (password_get_info($compte['mdp'])['algoName'] === 'unknown') {
                    $db->query('UPDATE ' . $table . ' SET mdp = ? WHERE id = ?',
                        [password_hash($compte['mdp'], PASSWORD_DEFAULT), $compte['id']]);
                    $total++;
                }
            }
        }

        CLI::write($total . ' mot(s) de passe hache(s).', 'green');
    }
}
