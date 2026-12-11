# Refaire l’application BDE soi-même

Ce guide propose de reconstruire l’application petit à petit, sans framework. Le but est de comprendre le rôle de chaque fichier, pas seulement de recopier le résultat.

## 1. Ce que fait la démo

L’application présente les espaces suivants :

- **Agenda** : événements publiés, chargés depuis MySQL, avec filtres et photos.
- **Profil** : informations d’un membre, points et historique d’exemple.
- **Rendez-vous** : demandes partagées en base, avec statut de confirmation.
- **Veille** : ressources sur la cybersécurité et les données personnelles.
- **Messages** : conversations privées actualisées automatiquement.
- **Modération** : publication des événements, traitement des rendez-vous et ajout de photos.

La connexion, les rôles, les événements, les rendez-vous et le chat utilisent PHP et MySQL. Les inscriptions aux événements et les points du profil restent des données de démonstration côté navigateur. Le chat interroge le serveur toutes les 2,5 secondes : il est quasi instantané, mais n’utilise pas de WebSocket.

## 2. Préparer les fichiers

Depuis la racine du workspace :

```sh
mkdir -p "BDE APP/assets/css" "BDE APP/assets/js"
touch "BDE APP/index.php"
touch "BDE APP/assets/css/app.css"
touch "BDE APP/assets/js/app.js"
```

On obtient cette structure :

```text
BDE APP/
├── GUIDE.md
├── index.php
├── login.php
├── register.php
├── database/
│   ├── schema.sql
│   ├── upgrade_2026_12.sql
│   ├── upgrade_2026_13_accounts.sql
│   └── setup_owner.php
├── api/
│   └── chat.php
├── src/
│   ├── auth.php
│   └── database.php
├── uploads/
│   └── events/
└── assets/
    ├── css/
    │   └── app.css
    └── js/
        └── app.js
```

Le navigateur reçoit `index.php`. Le fichier contient le HTML et traite les actions de modération. `login.php` gère la connexion, `api/chat.php` les conversations et `src/` la connexion PDO et les contrôles de rôle. Les images téléversées vont dans `uploads/events/` et leurs références sont enregistrées dans MySQL.

## 3. Construire la page HTML

Commence par le squelette HTML dans `index.php`. Dans la partie `<head>`, ajoute au minimum :

```html
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Le BDE — La vie du campus</title>
<link rel="stylesheet" href="assets/css/app.css">
<script defer src="assets/js/app.js"></script>
```

La balise `viewport` permet au navigateur mobile d’utiliser la largeur réelle du téléphone. `defer` charge le JavaScript sans bloquer la page, puis l’exécute après la lecture du HTML.

Dans `<body>`, crée cette hiérarchie :

```html
<div class="app-frame">
    <aside class="desktop-rail">Navigation ordinateur</aside>
    <div class="app-main">
        <header class="topbar">Logo et accès au profil</header>
        <main>
            <section id="view-agenda" class="view">Contenu agenda</section>
            <section id="view-profil" class="view" hidden>Contenu profil</section>
            <section id="view-rendezvous" class="view" hidden>Formulaire</section>
            <section id="view-veille" class="view" hidden>Ressources</section>
        </main>
        <nav class="bottom-nav">Navigation téléphone</nav>
    </div>
</div>
<div id="toast" role="status" aria-live="polite"></div>
```

La navigation de téléphone et celle d’ordinateur peuvent afficher les mêmes boutons. Chaque bouton reçoit un attribut `data-view`, par exemple :

```html
<button type="button" data-view="agenda">Agenda</button>
<button type="button" data-view="profil">Profil</button>
```

La valeur doit correspondre au suffixe de l’identifiant de la section (`view-agenda`, `view-profil`, etc.). Utilise des `<button>` pour les actions, des `<a>` pour les liens et associe chaque champ de formulaire à un `<label>`.

## 4. Faire une mise en page mobile d’abord

Commence `app.css` par les couleurs, la police et quelques règles globales :

```css
:root {
    --ink: #202a28;
    --paper: #f6f7f2;
    --green: #245c4b;
    --coral: #e56c55;
    font-family: sans-serif;
    color: var(--ink);
    background: var(--paper);
}

* { box-sizing: border-box; }
body { min-width: 320px; margin: 0; }
button, input, select, textarea { font: inherit; }
```

Écris d’abord les règles pour un petit écran : contenu avec marges étroites, navigation fixée en bas, boutons assez grands pour être touchés et sections empilées. Ensuite seulement, ajoute une adaptation ordinateur :

```css
.desktop-rail { display: none; }
.bottom-nav { position: fixed; inset: auto 0 0; }

@media (min-width: 760px) {
    .app-frame { display: grid; grid-template-columns: 220px minmax(0, 1fr); }
    .desktop-rail { display: flex; }
    .bottom-nav { display: none; }
}
```

Teste les tailles étroites (par exemple 360 px) avant d’ajouter des détails décoratifs. Vérifie que le texte ne sort pas de l’écran et que le contenu n’est pas caché derrière la navigation basse. La feuille complète actuelle montre une organisation possible : [app.css](assets/css/app.css).

## 5. Définir les données de démonstration

Dans `app.js`, place les événements dans un tableau d’objets :

```js
const events = [
    {
        id: 'atelier-cyber',
        day: '17',
        month: 'DÉC',
        title: 'Atelier : protéger ses comptes',
        category: 'atelier',
        categoryLabel: 'ATELIER CYBER',
        time: '12:30 — 13:30',
        place: 'Salle B204'
    }
];
```

L’`id` sert à retrouver l’événement sans dépendre de son titre. `category` sert au filtre. Les actualités peuvent être organisées de la même façon avec un titre, un résumé, une catégorie, une source et une URL.

Ces tableaux sont temporaires : pour une vraie application, les données devront venir d’une base de données ou d’une API PHP.

## 6. Afficher et filtrer l’agenda

La fonction de rendu transforme les objets en éléments HTML. Crée les nœuds avec `document.createElement`, puis insère les titres et textes avec `textContent` : cela évite d’interpréter un titre comme du code HTML.

```js
function renderEvents() {
    const list = document.querySelector('#event-list');
    list.replaceChildren();

    events.forEach((event) => {
        const row = document.createElement('article');
        const title = document.createElement('h3');
        title.textContent = event.title;
        row.append(title);
        list.append(row);
    });
}
```

Pour ajouter le filtre :

1. Donne à chaque bouton un attribut, par exemple `data-filter="atelier"`.
2. Garde la catégorie sélectionnée dans une variable JavaScript.
3. Filtre le tableau avant de le rendre : `events.filter(event => filtre === 'all' || event.category === filtre)`.
4. Mets à jour le style et `aria-pressed` du bouton sélectionné.

L’inscription de la démo est mémorisée ainsi :

```js
const idsInscrits = new Set(
    JSON.parse(localStorage.getItem('bde-joined-events') || '[]')
);

localStorage.setItem('bde-joined-events', JSON.stringify([...idsInscrits]));
```

Après une inscription ou une annulation, sauvegarde les identifiants puis relance le rendu de la liste. `localStorage` survit au rechargement de la page, mais seulement dans le navigateur courant.

## 7. Construire le profil et les points

Le profil de la démo contient des exemples de participations déjà confirmées. Pour le reconstruire, sépare bien trois notions :

- **Inscription** : l’étudiant a demandé une place.
- **Présence** : le BDE a confirmé qu’il a participé.
- **Points** : ils sont ajoutés après confirmation de la présence.

Ne crédite donc pas de points au simple clic sur « Participer ». Dans cette maquette, le total de 120 points et l’historique sont des exemples écrits dans `app.js`; ils ne correspondent pas à un vrai compte. Un vrai système devra calculer les points côté serveur à partir des présences confirmées.

La barre de progression est calculée par rapport au palier suivant. Pour un total `points` et un palier `palier`, le pourcentage est `Math.min(100, points / palier * 100)`. Affecte ce pourcentage à la largeur de la barre CSS.

## 8. Créer le formulaire de rendez-vous

Dans `index.php`, ajoute un formulaire avec sujet, membre du BDE, date, horaire et message. Les champs obligatoires doivent avoir `required`. Donne un `id` à chacun et un `name` pour pouvoir récupérer sa valeur.

Le formulaire envoie une requête POST à `index.php`. PHP vérifie la session, le jeton CSRF, le sujet, la date future et que la personne choisie possède bien un rôle modérateur, puis enregistre la demande dans la table `appointments` avec le statut `demande`. Le panneau de modération permet ensuite de filtrer les demandes, puis de les confirmer ou de les annuler. La liste de l’étudiant est chargée depuis MySQL ; elle est donc partagée entre appareils.

Le statut « confirmé » n’est attribué que par un modérateur. L’invité ne peut pas envoyer de demande.

## 9. Ajouter la veille cyber et data

La veille actuelle est chargée par `api/veille.php`, qui interroge le flux RSS de recherche Google Actualités avec des requêtes limitées au domaine `www.usine-digitale.fr`. Le serveur vérifie le domaine indiqué par la source RSS, trie par date, garde les publications des six derniers mois et renvoie titre, date et lien. La recherche prend le terme saisi et la catégorie (`cyber`, `data` ou `all`). Le navigateur crée les cartes à partir de cette réponse ; aucun titre d’article n’est codé en dur.

Le flux RSS direct de L’Usine Digitale est protégé contre l’accès automatisé dans l’environnement de développement. La page affiche donc explicitement Google Actualités comme intermédiaire et ouvre le lien de l’article. Un cache d’une minute et le dernier résultat valide aident pendant les erreurs transitoires ; si aucun résultat précédent n’existe et que la source est inaccessible, l’interface affiche une erreur plutôt que d’inventer des articles. Pour rendre la veille indépendante de ce service, il faudra un flux/API autorisé par l’éditeur.

## 10. Faire fonctionner la navigation

Les boutons portent `data-view`. Quand l’un est cliqué, masque toutes les sections puis affiche celle dont l’identifiant correspond :

```js
function setView(name) {
    document.querySelectorAll('.view').forEach((view) => {
        const active = view.id === `view-${name}`;
        view.hidden = !active;
    });
}

document.querySelectorAll('[data-view]').forEach((button) => {
    button.addEventListener('click', () => setView(button.dataset.view));
});
```

Ajoute ensuite la classe visuelle `is-active` au bouton choisi et mets à jour `aria-current` dans la navigation mobile. Les boutons de la barre ordinateur et de la barre mobile peuvent utiliser la même fonction.

## 11. Lancer et tester

La connexion utilise PDO MySQL. Le PHP système du workspace peut ne pas avoir le pilote `pdo_mysql`; utilise celui fourni avec XAMPP.

1. Démarre **MySQL/MariaDB** depuis le panneau XAMPP.
2. Ouvre <http://localhost/phpmyadmin>, choisis **Importer** et sélectionne `BDE APP/database/schema.sql` pour une installation neuve.
3. Si `bde_app` existe déjà depuis la première version, importe les migrations `upgrade_2026_12.sql` puis `upgrade_2026_13_accounts.sql`, dans cet ordre. Elles ajoutent les tables sociales, les rôles owner/élève admin et les champs prénom/nom sans supprimer tes événements.
4. Le schéma complet contient les rôles, comptes, journaux de connexion, événements, participations, rendez-vous, conversations, messages et photos.
5. Les valeurs par défaut de connexion sont `127.0.0.1`, base `bde_app`, utilisateur `root` et mot de passe vide, configuration courante de XAMPP local. Si ton installation diffère, définis `BDE_DB_HOST`, `BDE_DB_NAME`, `BDE_DB_USER` et `BDE_DB_PASSWORD` dans l’environnement du serveur.

Depuis un terminal, démarre le serveur avec le PHP XAMPP :

```sh
cd /opt/lampp/htdocs/php-intro
/opt/lampp/bin/php -S localhost:8002 -t "BDE APP"
```

Ouvre ensuite <http://localhost:8002/login.php>. Si le port `8002` est déjà occupé, choisis-en un autre et remplace-le dans la commande et l’adresse.

Comptes SQL de démonstration créés par le schéma :

| Rôle | Adresse | Mot de passe |
|---|---|---|
| Étudiant | `etudiant@ipssi.fr` | `Campus2026!` |
| Modérateur | `moderateur@ipssi.fr` | `Bde2026!` |

Le bouton « Continuer en invité » ouvre l’agenda en lecture seule. Les mots de passe de démonstration sont publics et ne doivent pas être réutilisés pour un service réel.

La page `register.php` crée uniquement des comptes étudiants. Le rôle ne vient jamais d’un champ du formulaire. Pour créer le owner principal une seule fois, exécute depuis la racine du workspace :

```sh
/opt/lampp/bin/php "BDE APP/database/setup_owner.php"
```

Le script utilise l’adresse owner configurée et demande le mot de passe dans le terminal avec une saisie masquée. Après création, connecte-toi par l’onglet **Équipe BDE**. L’onglet **Comptes**, visible uniquement pour ce owner, permet ensuite de promouvoir un étudiant en **Élève admin** ou de lui retirer ce rôle. Ne communique pas le mot de passe dans le chat et ne le mets pas dans un fichier du projet.

Vérifie manuellement ces points :

- les quatre boutons de navigation affichent le bon écran ;
- les filtres de l’agenda montrent seulement la catégorie choisie ;
- une inscription reste affichée après rechargement ;
- l’inscription seule ne change pas les points ;
- les champs obligatoires empêchent un formulaire vide ;
- une demande sauvegardée apparaît dans « Mes demandes » ;
- les filtres cyber/data affichent les bons liens ;
- un étudiant ne voit pas le panneau de modération ;
- un étudiant peut créer un compte avec prénom, nom, e-mail et mot de passe ;
- seul le owner voit l’onglet **Comptes** et peut modifier le rôle d’un étudiant ;
- un événement en brouillon n’apparaît pas au public ; le bouton **Publier** le rend visible dans l’agenda ;
- le modérateur peut filtrer les événements par catégorie, publier, annuler ou supprimer un événement ;
- une demande de rendez-vous passe de « demande » à « confirmé » depuis la modération ;
- étudiant et modérateur peuvent ouvrir une conversation privée et s’échanger des messages ;
- une photo JPEG, PNG ou WebP de moins de 5 Mo peut être associée à un événement et apparaît dans l’agenda ;
- les tentatives réussies et échouées apparaissent dans la table `login_attempts` ;
- l’écran fonctionne sur un téléphone étroit et sur un écran large ;
- la console du navigateur ne signale pas d’erreur JavaScript.

Contrôle aussi la syntaxe depuis le terminal :

```sh
/opt/lampp/bin/php -l "BDE APP/index.php"
/opt/lampp/bin/php -l "BDE APP/login.php"
node --check "BDE APP/assets/js/app.js"
```

## 12. Comprendre les accès et les journaux

La table `login_attempts` contient l’adresse saisie, l’adresse IP, l’heure et le résultat de la tentative. Elle ne contient jamais le mot de passe. Pour consulter les dernières tentatives dans phpMyAdmin :

```sql
SELECT email_used, requested_role, ip_address, was_successful, attempted_at
FROM login_attempts
ORDER BY attempted_at DESC
LIMIT 50;
```

La table `events` contient les événements créés par les modérateurs. Un événement n’apparaît à l’agenda que si son statut est `publie`. La suppression définitive est réservée à l’équipe de modération, demande une confirmation dans le navigateur et supprime aussi les participations et photos associées. La table `event_participations` distingue une inscription (`inscrit`) d’une présence confirmée (`present`); la validation doit rester réservée au BDE.

La table `appointments` conserve les demandes et leur statut. `chat_conversations` et `chat_messages` stockent les échanges privés. Les nouveaux messages sont recherchés périodiquement par `api/chat.php`. La table `event_media` relie les photos aux événements ; le serveur n’accepte que JPEG, PNG ou WebP jusqu’à 5 Mo et génère lui-même le nom du fichier.

Les comptes et mots de passe actuels servent à tester l’application sur sa machine. Avant toute mise en ligne, remplace les comptes de démonstration, crée les comptes depuis une interface administrateur protégée, configure un compte SQL dédié (pas `root`), ajoute HTTPS et une durée de conservation des journaux. Les adresses IP et tentatives sont des données personnelles : limite leur accès et leur durée de conservation. Les inscriptions aux événements et certains points du profil utilisent encore `localStorage` et ne sont donc pas partagés entre appareils.

Pour retrouver l’implémentation actuelle, compare ce guide avec [index.php](index.php), [app.css](assets/css/app.css) et [app.js](assets/js/app.js). Essaie de refaire chaque étape dans un dossier de test, puis compare seulement après avoir tenté de la coder.