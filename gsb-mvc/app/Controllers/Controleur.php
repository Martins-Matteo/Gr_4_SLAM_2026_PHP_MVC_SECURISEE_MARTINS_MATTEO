<?php
// acces au controller parent pour l'heritage
namespace App\Controllers;

use CodeIgniter\Controller;

/**
 * Controleur de l'application GSB - Gestion des frais.
 *
 * - la fonction index() est le CONTROLEUR FRONTAL : elle analyse l'etat du
 *   site (session, action demandee) et decide de la fonction a executer ;
 * - les autres fonctions publiques forment le controleur principal : elles
 *   appellent le Modele puis chargent la vue correspondante.
 */
class Controleur extends BaseController
{
    // SECURITE (force brute / captcha) : seuils appliques a la connexion
    private const ECHECS_CAPTCHA = 3;    // calcul de verification demande apres 3 echecs
    private const ECHECS_BLOCAGE = 5;    // connexion bloquee apres 5 echecs...
    private const DUREE_BLOCAGE  = 900;  // ...pendant 15 minutes (900 secondes)

    // =================================================================
    // CONTROLEUR FRONTAL
    // =================================================================
    public function index()
    {
        $session = session();

        // action demandee : par un formulaire (POST) ou par un lien (GET)
        $action = $this->request->getPost('action') ?? $this->request->getGet('action') ?? '';

        // ---------- pages accessibles sans etre connecte ----------
        if ($action === 'connexion') {
            return $this->connexion();
        }

        if ($action === 'mentions') {
            return $this->mentions();
        }

        // ---------- utilisateur non connecte : formulaire de connexion ----------
        if (! $session->get('id')) {
            return $this->formulaireConnexion();
        }

        // ---------- utilisateur connecte ----------
        $role = $session->get('role');

        if ($action === 'deconnexion') {
            return $this->deconnexion();
        }

        // ---------- actions reservees au visiteur medical ----------
        $actionsVisiteur = [
            'accueil', 'consulter', 'saisir', 'enregistrerForfait',
            'ajouterHorsForfait', 'supprimerHorsForfait', 'cloturerFiche',
        ];

        // ---------- actions reservees au comptable ----------
        $actionsComptable = ['comptable', 'comptableFiche', 'validerFiche', 'rembourserFiche'];

        // ---------- actions reservees a l'administrateur ----------
        $actionsAdmin = ['admin', 'adminFormulaire', 'adminEnregistrer', 'adminSupprimer'];

        if (in_array($action, $actionsAdmin, true) && $role !== 'administrateur') {
            return $this->refuserAction($action, $role);
        }

        if (in_array($action, $actionsVisiteur, true) && $role !== 'visiteur') {
            return $this->refuserAction($action, $role);
        }

        if (in_array($action, $actionsComptable, true) && $role !== 'comptable') {
            return $this->refuserAction($action, $role);
        }

        switch ($action) {
            // --- visiteur medical ---
            case 'consulter':
                return $this->consulter();

            case 'saisir':
                return $this->saisir();

            case 'enregistrerForfait':
                return $this->enregistrerForfait();

            case 'ajouterHorsForfait':
                return $this->ajouterHorsForfait();

            case 'supprimerHorsForfait':
                return $this->supprimerHorsForfait();

            case 'cloturerFiche':
                return $this->cloturerFiche();

            // --- comptable ---
            case 'comptable':
                return $this->comptable();

            case 'comptableFiche':
                return $this->comptableFiche();

            case 'validerFiche':
                return $this->validerFiche();

            case 'rembourserFiche':
                return $this->rembourserFiche();

            // --- administrateur ---
            case 'admin':
                return $this->admin();

            case 'adminFormulaire':
                return $this->adminFormulaire();

            case 'adminEnregistrer':
                return $this->adminEnregistrer();

            case 'adminSupprimer':
                return $this->adminSupprimer();

            // --- page d'accueil selon le role ---
            default:
                if ($role === 'comptable') {
                    return $this->comptable();
                }

                if ($role === 'administrateur') {
                    return $this->admin();
                }

                return $this->accueil();
        }
    }
    // ---------------------------
    // fin du controleur frontal
    // ---------------------------

    // =================================================================
    // CONNEXION / DECONNEXION
    // =================================================================

    /**
     * Affiche le formulaire de connexion.
     */
    public function formulaireConnexion($erreur = '', $avecCaptcha = false)
    {
        $data['erreur']  = $erreur;
        $data['captcha'] = '';

        // SECURITE (captcha) : un calcul simple est tire au hasard et sa reponse
        // est gardee dans la session (jamais envoyee au navigateur)
        if ($avecCaptcha) {
            $a = random_int(1, 9);
            $b = random_int(1, 9);
            session()->set('captcha', $a + $b);
            $data['captcha'] = $a . ' + ' . $b;
        }

        return view('vueConnexion', $data);
    }

    /**
     * Verifie les identifiants saisis et ouvre la session.
     */
    public function connexion()
    {
        $login = trim((string) $this->request->getPost('login'));
        $mdp   = (string) $this->request->getPost('mdp');

        // controle de saisie : champs obligatoires
        if ($login === '' || $mdp === '') {
            return $this->formulaireConnexion('Le login et le mot de passe sont obligatoires.');
        }

        // SECURITE (force brute) : nombre d'echecs recents pour ce login depuis cette adresse IP,
        // garde 15 minutes dans le cache de CodeIgniter (dossier writable/cache)
        $cleEchecs = 'echecs_' . sha1(mb_strtolower($login) . '|' . $this->request->getIPAddress());
        $echecs    = (int) cache($cleEchecs);

        if ($echecs >= self::ECHECS_BLOCAGE) {
            log_message('warning', 'Connexion bloquée (trop de tentatives) pour le login « {login} » depuis {ip}',
                ['login' => $this->pourJournal($login), 'ip' => $this->request->getIPAddress()]);

            return $this->formulaireConnexion('Trop de tentatives échouées. Réessayez dans 15 minutes.');
        }

        // SECURITE (captcha) : apres 3 echecs, le calcul de verification doit etre juste
        if ($echecs >= self::ECHECS_CAPTCHA && ! $this->captchaValide()) {
            $this->enregistrerEchec($cleEchecs, $echecs);

            return $this->formulaireConnexion('Le résultat du calcul de vérification est incorrect.', true);
        }

        // acces au modele
        $Modele = new \App\Models\Modele();

        // appel d'une fonction du modele
        try {
            $utilisateur = $Modele->getUtilisateurParLogin($login);
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException $e) {
            // LOG EMERGENCY : sans base de donnees, plus personne ne peut utiliser l'application
            log_message('emergency', 'Base de données inaccessible, application inutilisable : {erreur}', ['erreur' => $e->getMessage()]);

            return $this->formulaireConnexion('Le service est momentanément indisponible. Réessayez plus tard.');
        }

        // identifiants incorrects
        if ($utilisateur === null || ! $this->motDePasseValide($mdp, $utilisateur['mdp'])) {
            // LOG WARNING : echec de connexion (le mot de passe n'est jamais ecrit dans le journal)
            log_message('warning', 'Échec de connexion pour le login « {login} » depuis {ip}', ['login' => $this->pourJournal($login), 'ip' => $this->request->getIPAddress()]);

            // SECURITE (force brute) : l'echec est compte ; a partir du 3e, le calcul de verification s'affiche
            $echecs = $this->enregistrerEchec($cleEchecs, $echecs);

            return $this->formulaireConnexion('Identifiants incorrects.', $echecs >= self::ECHECS_CAPTCHA);
        }

        // connexion reussie : le compteur d'echecs est remis a zero
        cache()->delete($cleEchecs);

        // LOG INFO : connexion reussie
        log_message('info', 'Connexion de {login} (profil {role})', ['login' => $this->pourJournal($login), 'role' => $utilisateur['role']]);

        // SECURITE (variables de session) : un nouvel identifiant de session est
        // genere a la connexion et l'ancien est detruit. Un identifiant impose
        // avant la connexion (fixation de session) devient donc inutilisable.
        session()->regenerate(true);

        // ouverture de la session
        session()->set([
            'id'     => $utilisateur['id'],
            'nom'    => $utilisateur['nom'],
            'prenom' => $utilisateur['prenom'],
            'role'   => $utilisateur['role'],
        ]);

        // chaque profil arrive sur son propre espace
        if ($utilisateur['role'] === 'comptable') {
            return $this->comptable();
        }

        if ($utilisateur['role'] === 'administrateur') {
            return $this->admin();
        }

        return $this->accueil();
    }

    /**
     * SECURITE (force brute) : ajoute un echec au compteur, conserve 15 minutes.
     * @return int le nouveau nombre d'echecs
     */
    private function enregistrerEchec($cle, $echecs)
    {
        cache()->save($cle, $echecs + 1, self::DUREE_BLOCAGE);

        return $echecs + 1;
    }

    /**
     * SECURITE (captcha) : compare la reponse saisie au resultat garde en session.
     * La reponse ne sert qu'une fois : elle est effacee apres la verification.
     */
    private function captchaValide()
    {
        $attendu = session()->get('captcha');
        $saisi   = trim((string) $this->request->getPost('captcha'));
        session()->remove('captcha');

        return $attendu !== null && ctype_digit($saisi) && (int) $saisi === (int) $attendu;
    }

    /**
     * SECURITE (CRLF) : prepare une valeur saisie par l'utilisateur avant de
     * l'ecrire dans le journal. Les retours a la ligne (\r, \n) et les autres
     * caracteres de controle sont remplaces par un espace : un login comme
     * "x\r\nCRITICAL - ..." ne peut plus creer une fausse ligne dans le journal.
     */
    private function pourJournal($valeur)
    {
        return preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string) $valeur);
    }

    /**
     * SECURITE (controle des mots de passe) : verifie qu'un nouveau mot de passe
     * est robuste : au moins 12 caracteres, avec une majuscule, une minuscule,
     * un chiffre et un caractere special (recommandations de l'ANSSI / CNIL).
     */
    private function motDePasseRobuste($mdp)
    {
        return mb_strlen($mdp) >= 12
            && preg_match('/[A-Z]/', $mdp)
            && preg_match('/[a-z]/', $mdp)
            && preg_match('/[0-9]/', $mdp)
            && preg_match('/[^A-Za-z0-9]/', $mdp);
    }

    /**
     * Compare le mot de passe saisi avec l'empreinte enregistree en base.
     * SECURITE (hachage) : seuls les mots de passe haches avec password_hash()
     * (algorithme bcrypt) sont acceptes. L'ancienne comparaison en clair a ete
     * supprimee : les mots de passe existants ont ete haches avec la commande
     * « php spark gsb:hacher-mdp ».
     */
    private function motDePasseValide($mdpSaisi, $mdpEnBase)
    {
        return password_verify($mdpSaisi, $mdpEnBase);
    }

    /**
     * Ferme la session et revient au formulaire de connexion.
     */
    public function deconnexion()
    {
        session()->destroy();

        return $this->formulaireConnexion();
    }

    // =================================================================
    // ACCUEIL
    // =================================================================

    /**
     * Affiche l'accueil du visiteur : etat et total de la fiche du mois choisi.
     */
    public function accueil()
    {
        $idVisiteur = session()->get('id');
        $mois       = $this->moisDemande();

        $Modele = new \App\Models\Modele();

        $donnees = [
            'fiche'         => $Modele->getFicheFrais($idVisiteur, $mois),
            'lignesForfait' => $Modele->getLignesForfait($idVisiteur, $mois),
            'lignesHors'    => $Modele->getLignesHorsForfait($idVisiteur, $mois),
            'moisListe'     => $Modele->getMoisDisponibles($idVisiteur),
        ];

        // jeu de donnees transmis a la vue
        $data['resultat'] = $donnees;
        $data['mois']     = $mois;
        $data['total']    = $this->calculerTotal($donnees['lignesForfait'], $donnees['lignesHors']);

        return view('vueAccueil', $data);
    }

    // =================================================================
    // CAS D'UTILISATION : CONSULTER FICHE DE FRAIS
    // =================================================================
    public function consulter()
    {
        $idVisiteur = session()->get('id');
        $mois       = $this->moisDemande();

        $Modele = new \App\Models\Modele();

        $donnees = [
            'fiche'         => $Modele->getFicheFrais($idVisiteur, $mois),
            'lignesForfait' => $Modele->getLignesForfait($idVisiteur, $mois),
            'lignesHors'    => $Modele->getLignesHorsForfait($idVisiteur, $mois),
            'moisListe'     => $Modele->getMoisDisponibles($idVisiteur),
        ];

        $data['resultat'] = $donnees;
        $data['mois']     = $mois;
        $data['total']    = $this->calculerTotal($donnees['lignesForfait'], $donnees['lignesHors']);

        return view('vueConsulter', $data);
    }

    // =================================================================
    // CAS D'UTILISATION : SAISIR FICHE DE FRAIS
    // =================================================================

    /**
     * Affiche le formulaire de saisie du mois choisi.
     * La fiche du mois est creee automatiquement si elle n'existe pas encore.
     */
    public function saisir($message = '', $erreur = '')
    {
        $idVisiteur = session()->get('id');
        $mois       = $this->moisDemande();

        $Modele = new \App\Models\Modele();

        $fiche = $Modele->getFicheFrais($idVisiteur, $mois);

        if ($fiche === null) {
            try {
                $Modele->creerFicheFrais($idVisiteur, $mois);
                $fiche = $Modele->getFicheFrais($idVisiteur, $mois);
            } catch (\Throwable $e) {
                $fiche = null;
                $cause = $e->getMessage();
            }

            if ($fiche === null) {
                // LOG CRITICAL : la saisie des frais est impossible pour ce visiteur
                log_message('critical', 'Création impossible de la fiche {mois} du visiteur {id} : {cause}',
                    ['mois' => $mois, 'id' => $idVisiteur, 'cause' => $cause ?? 'la transaction a échoué (erreur SQL détaillée juste avant dans le journal)']);

                return view('vueMessage', ['message' => "La fiche du mois n'a pas pu être créée. Réessayez plus tard ou contactez l'administrateur."]);
            }
        }

        $donnees = [
            'fiche'         => $fiche,
            'lignesForfait' => $Modele->getLignesForfait($idVisiteur, $mois),
            'lignesHors'    => $Modele->getLignesHorsForfait($idVisiteur, $mois),
            'moisListe'     => $Modele->getMoisDisponibles($idVisiteur),
        ];

        $data['resultat'] = $donnees;
        $data['mois']     = $mois;
        $data['total']    = $this->calculerTotal($donnees['lignesForfait'], $donnees['lignesHors']);
        $data['message']  = $message;
        $data['erreur']   = $erreur;

        return view('vueSaisie', $data);
    }

    /**
     * Enregistre les quantites des frais forfaitises.
     */
    public function enregistrerForfait()
    {
        $idVisiteur = session()->get('id');
        $mois       = $this->moisDemande();

        $Modele = new \App\Models\Modele();

        // la fiche doit exister et etre encore modifiable (etat CR)
        $fiche = $Modele->getFicheFrais($idVisiteur, $mois);

        if ($fiche === null || $fiche['idEtat'] !== 'CR') {
            // LOG ERROR : modification d'une fiche qui n'est plus en cours de saisie (refusee)
            log_message('error', 'Modification refusée : fiche {mois} du visiteur {id} à l\'état {etat}',
                ['mois' => $mois, 'id' => $idVisiteur, 'etat' => $fiche['idEtat'] ?? 'inexistante']);

            return $this->saisir('', "Cette fiche n'est plus modifiable.");
        }

        $quantites = $this->request->getPost('quantite');

        if (! is_array($quantites)) {
            $quantites = [];
        }

        // controle de saisie : entiers positifs ou nuls
        foreach ($quantites as $idFrais => $quantite) {
            if (! ctype_digit((string) $quantite)) {
                return $this->saisir('', 'Les quantités doivent être des nombres entiers positifs ou nuls.');
            }
        }

        // LOG DEBUG : valeurs recues, utiles pour mettre au point le calcul des frais
        log_message('debug', 'Quantités forfait reçues pour {id} / {mois} : {quantites}',
            ['id' => $idVisiteur, 'mois' => $mois, 'quantites' => json_encode($quantites)]);

        foreach ($quantites as $idFrais => $quantite) {
            $Modele->majQuantiteForfait($idVisiteur, $mois, $idFrais, (int) $quantite);
        }

        $Modele->majFiche($idVisiteur, $mois);

        return $this->saisir('Les frais forfaitisés ont été enregistrés.');
    }

    /**
     * Ajoute un frais hors forfait apres controle des saisies.
     */
    public function ajouterHorsForfait()
    {
        $idVisiteur = session()->get('id');
        $mois       = $this->moisDemande();

        $libelle = trim((string) $this->request->getPost('libelle'));
        $date    = trim((string) $this->request->getPost('date'));
        $montant = str_replace(',', '.', trim((string) $this->request->getPost('montant')));

        $Modele = new \App\Models\Modele();

        $fiche = $Modele->getFicheFrais($idVisiteur, $mois);

        if ($fiche === null || $fiche['idEtat'] !== 'CR') {
            return $this->saisir('', "Cette fiche n'est plus modifiable.");
        }

        // controle de saisie : libelle
        if ($libelle === '' || mb_strlen($libelle) > 100) {
            return $this->saisir('', 'Le libellé est obligatoire (100 caractères maximum).');
        }

        // controle de saisie : date valide, ni dans le futur, ni vieille de plus d'un an
        $dateSaisie = \DateTime::createFromFormat('Y-m-d', $date);

        if ($dateSaisie === false
            || $dateSaisie > new \DateTime()
            || $dateSaisie < (new \DateTime())->modify('-1 year')) {
            return $this->saisir('', 'La date est invalide : elle doit dater de moins d\'un an et ne pas être dans le futur.');
        }

        // controle de saisie : montant numerique strictement positif
        if (! is_numeric($montant) || (float) $montant <= 0) {
            return $this->saisir('', 'Le montant doit être un nombre supérieur à 0.');
        }

        $Modele->ajouterHorsForfait($idVisiteur, $mois, $libelle, $date, (float) $montant);
        $Modele->majFiche($idVisiteur, $mois);

        return $this->saisir('Le frais hors forfait a été ajouté.');
    }

    /**
     * Supprime un frais hors forfait de la fiche en cours de saisie.
     */
    public function supprimerHorsForfait()
    {
        $idVisiteur = session()->get('id');
        $mois       = $this->moisDemande();
        $id         = (int) $this->request->getPost('id');

        $Modele = new \App\Models\Modele();

        $fiche = $Modele->getFicheFrais($idVisiteur, $mois);

        if ($fiche === null || $fiche['idEtat'] !== 'CR') {
            return $this->saisir('', "Cette fiche n'est plus modifiable.");
        }

        $nb = $Modele->supprimerHorsForfait($id, $idVisiteur);
        $Modele->majFiche($idVisiteur, $mois);

        if ($nb === 0) {
            return $this->saisir('', 'Ce frais hors forfait est introuvable.');
        }

        // LOG NOTICE : suppression d'une donnee (evenement normal mais a tracer)
        log_message('notice', 'Frais hors forfait n° {num} supprimé par le visiteur {id} (fiche {mois})',
            ['num' => $id, 'id' => $idVisiteur, 'mois' => $mois]);

        return $this->saisir('Le frais hors forfait a été supprimé.');
    }

    // =================================================================
    // CAS D'UTILISATION : CLOTURER SA FICHE (VISITEUR)
    // =================================================================

    /**
     * Le visiteur cloture sa fiche du mois : elle passe de l'etat
     * "saisie en cours" (CR) a l'etat "saisie cloturee" (CL) et n'est
     * plus modifiable. Elle devient alors visible du comptable.
     */
    public function cloturerFiche()
    {
        $idVisiteur = session()->get('id');
        $mois       = $this->moisDemande();

        $Modele = new \App\Models\Modele();

        $fiche = $Modele->getFicheFrais($idVisiteur, $mois);

        if ($fiche === null || $fiche['idEtat'] !== 'CR') {
            return $this->saisir('', 'Cette fiche ne peut plus être clôturée.');
        }

        $Modele->majFiche($idVisiteur, $mois);
        $Modele->changerEtat($idVisiteur, $mois, 'CL');

        return $this->saisir('La fiche a été clôturée et transmise au service comptable.');
    }

    // =================================================================
    // ESPACE COMPTABLE
    // =================================================================

    /**
     * Liste des fiches de frais de tous les visiteurs, avec filtres
     * par visiteur et par etat.
     */
    public function comptable($message = '', $erreur = '')
    {
        $Modele = new \App\Models\Modele();

        $idVisiteur = (string) ($this->request->getGet('visiteur') ?? '');
        $idEtat     = (string) ($this->request->getGet('etat') ?? '');

        $donnees = [
            'fiches'    => $Modele->getFiches($idVisiteur, $idEtat),
            'visiteurs' => $Modele->getVisiteurs(),
            'etats'     => $Modele->getEtats(),
        ];

        $data['resultat']   = $donnees;
        $data['idVisiteur'] = $idVisiteur;
        $data['idEtat']     = $idEtat;
        $data['message']    = $message;
        $data['erreur']     = $erreur;

        return view('vueComptable', $data);
    }

    /**
     * Detail d'une fiche de frais d'un visiteur, avec les actions
     * de validation et de mise en remboursement.
     */
    public function comptableFiche($message = '', $erreur = '')
    {
        $idVisiteur = (string) ($this->request->getPost('visiteur') ?? $this->request->getGet('visiteur') ?? '');
        $mois       = $this->moisDemande();

        $Modele = new \App\Models\Modele();

        $fiche = $Modele->getFicheFrais($idVisiteur, $mois);

        if ($fiche === null) {
            return $this->comptable('', 'Cette fiche de frais est introuvable.');
        }

        $donnees = [
            'visiteur'      => $Modele->getVisiteur($idVisiteur),
            'fiche'         => $fiche,
            'lignesForfait' => $Modele->getLignesForfait($idVisiteur, $mois),
            'lignesHors'    => $Modele->getLignesHorsForfait($idVisiteur, $mois),
        ];

        $data['resultat']   = $donnees;
        $data['idVisiteur'] = $idVisiteur;
        $data['mois']       = $mois;
        $data['total']      = $this->calculerTotal($donnees['lignesForfait'], $donnees['lignesHors']);
        $data['message']    = $message;
        $data['erreur']     = $erreur;

        return view('vueComptableFiche', $data);
    }

    /**
     * Validation d'une fiche cloturee : le comptable enregistre le montant
     * valide et le nombre de justificatifs retenus, la fiche passe a l'etat
     * "validee et mise en paiement" (VA).
     */
    public function validerFiche()
    {
        $idVisiteur = (string) $this->request->getPost('visiteur');
        $mois       = $this->moisDemande();

        $montant = str_replace(',', '.', trim((string) $this->request->getPost('montantValide')));
        $nbJust  = trim((string) $this->request->getPost('nbJustificatifs'));

        $Modele = new \App\Models\Modele();

        $fiche = $Modele->getFicheFrais($idVisiteur, $mois);

        if ($fiche === null || $fiche['idEtat'] !== 'CL') {
            return $this->comptableFiche('', 'Seule une fiche clôturée peut être validée.');
        }

        // controles de saisie
        if (! is_numeric($montant) || (float) $montant < 0) {
            return $this->comptableFiche('', 'Le montant validé doit être un nombre positif.');
        }

        if (! ctype_digit($nbJust)) {
            return $this->comptableFiche('', 'Le nombre de justificatifs doit être un entier positif ou nul.');
        }

        $Modele->majEtatFiche($idVisiteur, $mois, 'VA', (float) $montant, (int) $nbJust);

        return $this->comptableFiche('La fiche a été validée et mise en paiement.');
    }

    /**
     * Une fiche validee passe a l'etat "remboursee" (RB) une fois le
     * virement effectue.
     */
    public function rembourserFiche()
    {
        $idVisiteur = (string) $this->request->getPost('visiteur');
        $mois       = $this->moisDemande();

        $Modele = new \App\Models\Modele();

        $fiche = $Modele->getFicheFrais($idVisiteur, $mois);

        if ($fiche === null || $fiche['idEtat'] !== 'VA') {
            return $this->comptableFiche('', 'Seule une fiche validée peut être marquée comme remboursée.');
        }

        $Modele->changerEtat($idVisiteur, $mois, 'RB');

        return $this->comptableFiche('La fiche a été marquée comme remboursée.');
    }

    // =================================================================
    // ESPACE ADMINISTRATEUR : GESTION DES COMPTES
    // =================================================================

    /**
     * Liste des comptes du type demande (visiteur, comptable ou
     * administrateur), avec le formulaire de creation ou de modification.
     */
    public function admin($message = '', $erreur = '', $compte = null)
    {
        $type = $this->typeDemande();

        $Modele = new \App\Models\Modele();

        $donnees = [
            'comptes' => $Modele->getComptes($type),
            'types'   => [
                'visiteur'       => 'Visiteurs médicaux',
                'comptable'      => 'Comptables',
                'administrateur' => 'Administrateurs',
            ],
        ];

        $data['resultat'] = $donnees;
        $data['type']     = $type;
        $data['compte']   = $compte;
        $data['message']  = $message;
        $data['erreur']   = $erreur;

        return view('vueAdmin', $data);
    }

    /**
     * Charge un compte existant dans le formulaire de modification.
     */
    public function adminFormulaire()
    {
        $type = $this->typeDemande();
        $id   = (string) ($this->request->getGet('compte') ?? '');

        $Modele = new \App\Models\Modele();
        $compte = $Modele->getCompte($type, $id);

        if ($compte === null) {
            return $this->admin('', 'Ce compte est introuvable.');
        }

        // marque le formulaire comme une modification
        $compte['idOrigine'] = $compte['id'];

        return $this->admin('', '', $compte);
    }

    /**
     * Creation ou modification d'un compte, apres controle des saisies.
     */
    public function adminEnregistrer()
    {
        $type      = $this->typeDemande();
        $idOrigine = trim((string) $this->request->getPost('idOrigine'));

        $donnees = [
            'id'           => trim((string) $this->request->getPost('id')),
            'nom'          => trim((string) $this->request->getPost('nom')),
            'prenom'       => trim((string) $this->request->getPost('prenom')),
            'login'        => trim((string) $this->request->getPost('login')),
            'mdp'          => (string) $this->request->getPost('mdp'),
            'adresse'      => trim((string) $this->request->getPost('adresse')),
            'cp'           => trim((string) $this->request->getPost('cp')),
            'ville'        => trim((string) $this->request->getPost('ville')),
            'dateEmbauche' => trim((string) $this->request->getPost('dateEmbauche')),
        ];

        // ---------- controles de saisie ----------
        foreach (['id', 'nom', 'prenom', 'login', 'adresse', 'cp', 'ville', 'dateEmbauche'] as $champ) {
            if ($donnees[$champ] === '') {
                return $this->admin('', 'Tous les champs sont obligatoires, sauf le mot de passe lors d\'une modification.', $donnees);
            }
        }

        if (mb_strlen($donnees['id']) > 4) {
            return $this->admin('', "L'identifiant ne peut pas dépasser 4 caractères.", $donnees);
        }

        if (mb_strlen($donnees['login']) > 20) {
            return $this->admin('', 'Le login ne peut pas dépasser 20 caractères.', $donnees);
        }

        if (! preg_match('/^[0-9]{5}$/', $donnees['cp'])) {
            return $this->admin('', 'Le code postal doit comporter 5 chiffres.', $donnees);
        }

        if (\DateTime::createFromFormat('Y-m-d', $donnees['dateEmbauche']) === false) {
            return $this->admin('', "La date d'embauche est invalide.", $donnees);
        }

        if ($idOrigine === '' && $donnees['mdp'] === '') {
            return $this->admin('', 'Le mot de passe est obligatoire à la création d\'un compte.', $donnees);
        }

        // SECURITE (controle des mots de passe) : un mot de passe faible est refuse
        if ($donnees['mdp'] !== '' && ! $this->motDePasseRobuste($donnees['mdp'])) {
            return $this->admin('', 'Le mot de passe doit contenir au moins 12 caractères, dont une majuscule, une minuscule, un chiffre et un caractère spécial.', $donnees);
        }

        $Modele = new \App\Models\Modele();

        try {
            if ($idOrigine === '') {
                $Modele->creerCompte($type, $donnees);
                $message = 'Le compte a été créé.';
            } else {
                $Modele->modifierCompte($type, $idOrigine, $donnees);
                $message = 'Le compte a été modifié.';
            }
        } catch (\Throwable $e) {
            return $this->admin('', 'Enregistrement impossible : cet identifiant ou ce login est déjà utilisé.', $donnees);
        }

        return $this->admin($message);
    }

    /**
     * Suppression d'un compte.
     */
    public function adminSupprimer()
    {
        $type = $this->typeDemande();
        $id   = (string) $this->request->getPost('compte');

        // un administrateur ne peut pas supprimer son propre compte
        if ($type === 'administrateur' && $id === session()->get('id')) {
            return $this->admin('', 'Vous ne pouvez pas supprimer votre propre compte.');
        }

        $Modele = new \App\Models\Modele();

        try {
            $nb = $Modele->supprimerCompte($type, $id);
        } catch (\Throwable $e) {
            return $this->admin('', 'Suppression impossible : des données liées existent encore.');
        }

        if ($nb === 0) {
            return $this->admin('', 'Ce compte est introuvable.');
        }

        return $this->admin('Le compte a été supprimé.');
    }

    // =================================================================
    // PAGES DIVERSES
    // =================================================================
    public function mentions()
    {
        return view('vueMentions');
    }

    /**
     * Page affichee lorsqu'un utilisateur demande une action qui ne
     * correspond pas a son profil.
     */
    public function accesRefuse($message = "Cette page n'est pas accessible avec votre profil.")
    {
        $data['message'] = $message;

        return view('vueMessage', $data);
    }

    /**
     * Refuse une action reservee a un autre profil et la trace dans le journal.
     * Depuis l'interface, ce cas ne peut pas arriver : il signale une adresse
     * modifiee a la main, donc une tentative d'acces a verifier rapidement.
     */
    private function refuserAction($action, $role)
    {
        // LOG ALERT : tentative d'acces a une fonction d'un autre profil
        log_message('alert', 'Tentative d\'accès refusée : action « {action} » demandée par {id} (profil {role}) depuis {ip}',
            ['action' => $action, 'id' => session()->get('id'), 'role' => $role, 'ip' => $this->request->getIPAddress()]);

        return $this->accesRefuse();
    }

    // =================================================================
    // FONCTIONS UTILITAIRES DU CONTROLEUR
    // =================================================================

    /**
     * Renvoie le mois demande (format AAAAMM) apres controle,
     * ou le mois courant si aucun mois valide n'est transmis.
     */
    private function moisDemande()
    {
        $mois = $this->request->getPost('mois') ?? $this->request->getGet('mois') ?? '';

        if (preg_match('/^[0-9]{4}(0[1-9]|1[0-2])$/', (string) $mois)) {
            return (string) $mois;
        }

        return date('Ym');
    }

    /**
     * Renvoie le type de compte demande dans l'espace administrateur,
     * apres controle : visiteur par defaut.
     */
    private function typeDemande()
    {
        $type = $this->request->getPost('type') ?? $this->request->getGet('type') ?? '';

        if (in_array($type, ['visiteur', 'comptable', 'administrateur'], true)) {
            return $type;
        }

        return 'visiteur';
    }

    /**
     * Calcule le total d'une fiche : frais forfaitises + frais hors forfait.
     */
    private function calculerTotal($lignesForfait, $lignesHors)
    {
        $total = 0.0;

        foreach ($lignesForfait as $ligne) {
            $total += (float) $ligne['total'];
        }

        foreach ($lignesHors as $ligne) {
            $total += (float) $ligne['montant'];
        }

        return $total;
    }
}
