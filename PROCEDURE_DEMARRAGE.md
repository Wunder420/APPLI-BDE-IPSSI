# Procédure de démarrage de l’application BDE

Ce document décrit le lancement local de l’application, la préparation de MariaDB, la création du compte owner et les choix faits pour cet environnement.

## État de l’environnement

- Application : `/opt/lampp/htdocs/php-intro/BDE APP`
- PHP et MariaDB : pile XAMPP installée dans `/opt/lampp`
- Serveur PHP de l’application : `http://localhost:8001/BDE%20APP/login.php`
- Base : `bde_app`
- Compte owner : `spdr.wundr@proton.me`

Au moment de la rédaction, la connexion owner a été vérifiée : l’application affiche le rôle **Owner** et l’espace de modération. MariaDB et le serveur PHP sont donc en service dans la session de développement actuelle.

## Démarrage initial

### 1. Démarrer MariaDB

Le lancement de XAMPP requiert les droits administrateur. Dans un terminal local :

```sh
sudo /opt/lampp/lampp startmysql
```

Saisir le mot de passe administrateur directement dans le terminal. Il ne faut pas le transmettre dans le chat.

### 2. Créer le schéma

Pour une base locale neuve, importer le schéma fourni :

```sh
/opt/lampp/bin/mysql -u root < "/opt/lampp/htdocs/php-intro/BDE APP/database/schema.sql"
```

Le fichier crée `bde_app`, les rôles, les comptes de démonstration et les tables utilisées par l’agenda, les rendez-vous, les messages et les photos. Il contient déjà les colonnes et tables des migrations présentes dans le dossier. Pour cette installation neuve, importer seulement `schema.sql` ; ne pas appliquer ensuite les migrations, qui ciblent les anciennes bases et pourraient tenter d’ajouter des éléments déjà présents.

Si le compte MariaDB `root` a un mot de passe, ajouter `-p` à la commande et le saisir à l’invite. Ne pas supprimer une base contenant des données pour refaire cette étape.

Pour une base BDE déjà créée, ne pas réimporter `schema.sql` : appliquer uniquement la migration correspondant à la nouvelle fonctionnalité :

```sh
/opt/lampp/bin/mysql -u root < "/opt/lampp/htdocs/php-intro/BDE APP/database/upgrade_2026_14_points.sql"
```

Cette migration crée le journal `point_adjustments`, utilisé pour conserver chaque ajout ou retrait de points et son motif.

### 3. Créer le compte owner

Exécuter le script prévu à cet effet :

```sh
/opt/lampp/bin/php "/opt/lampp/htdocs/php-intro/BDE APP/database/setup_owner.php"
```

Le script demande le mot de passe owner avec une saisie masquée, puis enregistre uniquement son empreinte sécurisée. Il exige un mot de passe de 8 à 72 octets et crée le compte `spdr.wundr@proton.me`. Si ce compte ou un rôle owner existe déjà, le script s’arrête sans modifier le compte.

### 4. Démarrer le serveur web

Depuis un terminal, lancer le serveur PHP de XAMPP :

```sh
/opt/lampp/bin/php -S localhost:8001 -t /opt/lampp/htdocs/php-intro
```

Ouvrir ensuite : <http://localhost:8001/BDE%20APP/login.php>. Le serveur intégré PHP est adapté au développement local, pas à une mise en production ou à une exposition publique.

Si ce serveur tourne déjà dans le terminal nommé `php`, ne pas lancer une seconde instance sur le même port. `Ctrl+C` l’arrête. Si le port `8001` est occupé, choisir un autre port libre dans la commande et dans l’adresse du navigateur.

## Connexion owner

1. Sur la page de connexion, sélectionner **Équipe BDE**. Le rôle owner utilise ce mode.
2. Saisir `spdr.wundr@proton.me`.
3. Saisir le mot de passe défini pendant l’exécution de `setup_owner.php`.
4. Après connexion, vérifier que l’en-tête affiche **Owner** et que la navigation propose **Modération**.

Ne pas inscrire le mot de passe dans ce document, dans le code ou dans le chat. Si le compte owner existe déjà mais que son mot de passe est perdu, le script de création ne le réinitialise pas ; il faut utiliser une procédure de réinitialisation dédiée plutôt que modifier directement la base avec un mot de passe en clair.

## Choix effectués

- **PHP XAMPP plutôt que le PHP système.** Le PHP système est en version 8.5, mais ne dispose pas du pilote `pdo_mysql`. Le PHP XAMPP (version 8.2.4 dans cet environnement) inclut `PDO` et `pdo_mysql`, nécessaires à `src/database.php`.
- **Port `8001` pour l’application BDE.** Le port `8000` était déjà utilisé par la tâche générique « Serveur PHP », qui lance le PHP système. Un port distinct permet d’utiliser le bon runtime sans remplacer cette tâche.
- **Document root à la racine du workspace.** Cela permet de servir le dossier BDE sans déplacer les fichiers ; le chemin du navigateur comprend donc `/BDE%20APP/` puisque le nom du dossier contient un espace.
- **Script `setup_owner.php` pour créer le owner.** Il masque la saisie et stocke une empreinte de mot de passe, au lieu d’insérer un secret en clair dans SQL.
- **Mode invité uniquement comme vérification provisoire.** Il confirme que la page et les données de démonstration s’affichent, mais ne valide ni MariaDB ni l’authentification. La vérification complète est l’accès au tableau de bord Owner après connexion.
- **Classement fondé sur les présences validées.** Le total additionne les points des événements où la présence est confirmée et les ajustements enregistrés. Une participation simplement demandée ne crédite pas de points.
- **Ajustements Owner enregistrés en journal.** Le Owner ajoute ou retire un nombre entier de points avec un motif obligatoire. Chaque entrée garde l’auteur et la date ; les points d’événement ne sont pas écrasés.
- **Shop volontairement vide.** La vue affiche uniquement « En construction » jusqu’à la définition du catalogue et du parcours d’achat.
- **Aucun secret enregistré.** Le mot de passe administrateur et le mot de passe owner sont saisis par l’utilisateur dans les invites locales et ne figurent pas dans ce guide.

## Configuration de la base

Par défaut, `src/database.php` utilise `127.0.0.1`, la base `bde_app`, l’utilisateur `root` et un mot de passe vide. Ces valeurs peuvent être remplacées par les variables d’environnement `BDE_DB_HOST`, `BDE_DB_NAME`, `BDE_DB_USER` et `BDE_DB_PASSWORD`. Il faut alors conserver une configuration cohérente entre MariaDB et PHP.

## Dépannage rapide

- **« La base de données est indisponible »** : vérifier que MariaDB tourne et que les variables `BDE_DB_*` correspondent aux identifiants locaux.
- **« could not find driver »** : démarrer le serveur avec `/opt/lampp/bin/php`, pas avec `php` si ce dernier désigne le PHP système.
- **« Identifiant, mot de passe ou type de compte incorrect »** : choisir **Équipe BDE**, vérifier l’adresse owner et utiliser le mot de passe créé dans le script. Cette erreur seule ne permet pas de distinguer une adresse, un rôle ou un mot de passe erroné.
- **Port déjà utilisé** : réutiliser le serveur déjà démarré ou choisir un autre port libre et mettre à jour l’URL.

Pour arrêter le serveur PHP, faire `Ctrl+C` dans son terminal. Pour arrêter MariaDB, exécuter `sudo /opt/lampp/lampp stopmysql` dans un terminal local.