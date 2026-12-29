# Unison

Une application de musique auto-hébergée, pour un petit cercle de proches. On colle un lien YouTube (ou on cherche un titre), Unison télécharge le son, le range dans une bibliothèque commune, et on l'écoute partout : sur ordinateur comme sur téléphone, écran éteint compris.

![L'accueil d'Unison sur ordinateur](docs/captures/accueil.jpg)

![Unison sur téléphone : accueil, lecteur, Mes écoutes](docs/captures/telephone.jpg)

Unison tourne chez moi, sur un Raspberry Pi 5, à l'adresse https://unison.pi5.ovh (sur invitation : pas d'inscription ouverte). Cette version 2 est une réécriture complète de la [première version](https://github.com/Progress-cmd/pi5_unison), en Symfony.

## Ce que ça fait

**Écouter**
- Une bibliothèque commune : titres, albums, artistes, et pour chacun ses playlists et ses favoris.
- Un lecteur complet : file d'attente (« Écouter juste après », « Ajouter à la file », titres à déplacer, à enregistrer en playlist), aléatoire, répétition, et reprise là où on s'était arrêté, d'un appareil à l'autre.
- Les commandes du système (écran verrouillé, notification, touches multimédia), des raccourcis clavier, et l'écoute écran éteint sur téléphone.
- « Paramètres audio » : volume, fondu entre les titres, minuteur de veille, et choix de la sortie (enceintes, casque) sur ordinateur.
- Installable comme une application, sur téléphone comme sur ordinateur : son icône, sa fenêtre, sans les barres du navigateur.
- En voiture (Android Auto) avec une application compatible Subsonic, comme [Tempus](https://github.com/eddyizm/tempus) : mot de passe à part, dans Compte, « Applications ». Les écoutes et les favoris suivent, et le mix instantané propose aussi des découvertes.
- Radio d'un titre : des titres proches (genre, artiste, écoutes), sans fin. En option, la file continue ainsi au lieu de s'arrêter.
- Des découvertes dans la radio : un titre sur trois vient d'en dehors de la bibliothèque, choisi d'après YouTube Music. Écouté en entier deux jours différents, mis en favori ou rangé dans une playlist, il reste ; sinon son fichier s'efface après 30 jours. Passé au bout de quelques secondes, il n'est plus proposé à ce compte. Chacun peut s'en passer (« Paramètres audio »).
- L'accueil propose 8 tuiles qui lancent chacune une file : au hasard, avec ou sans découvertes, ce qu'on n'écoute plus, ce qu'on n'a jamais lancé, ses habitudes à cette heure, ce que les autres aiment, une heure qui monte du calme au fort. Un interrupteur les remplace par des titres au hasard, pour chaque compte ; une tuile sans assez de titres ne s'affiche pas.
- Playlists intelligentes : elles se remplissent selon des règles (favoris, genres, date d'ajout, écoutes, durée), propres à chaque compte.
- Mode Ambiance du lecteur : des curseurs (énergie, rythme, découverte) et des genres, à écouter tout de suite ou à garder en playlist. L'énergie et le rythme sont mesurés sur le son.
- « Mes écoutes » : statistiques (semaine, moments de la journée, titres et artistes préférés) et historique complet.

**Ajouter de la musique**
- Une recherche qui montre d'abord ce qui est déjà dans la bibliothèque, fautes de frappe comprises (« linkin prak »), puis les titres et albums de YouTube Music, à importer d'un clic.
- Ou des liens collés : vidéos, titres YouTube Music, playlists entières.
- Le téléchargement se fait en arrière-plan : audio, pochette, forme d'onde, titre nettoyé (sans « (Official Video) », « [HD] »…), artistes et albums reconnus.

**Administrer**
- Tableau de bord : contenu, imports, écoutes, palmarès, place sur le disque.
- Erreurs à régler (imports, recherches, pages, erreurs JavaScript des navigateurs), avec « Relancer » et « Réglé ».
- Contenu : corriger un titre, fusionner des artistes, supprimer un titre ou un album.
- Doublons : le même titre importé depuis deux vidéos, à fusionner sans perdre écoutes, favoris ni playlists.
- Comptes : création avec un lien par e-mail pour choisir son mot de passe, rôle admin, désactivation.
- Annonces affichées une fois à chaque compte, et maintenance des fichiers (audio ou pochettes manquants, fichiers orphelins, cookies YouTube).

Et quelques surprises à découvrir.

## Technique

| | |
| --- | --- |
| Application | PHP 8.4, Symfony 7.4, Doctrine ORM, MariaDB |
| Interface | Twig, Turbo et Stimulus (Hotwire), AssetMapper : pas d'étape de build JavaScript |
| Téléchargement | yt-dlp et ffmpeg, dans un worker Symfony Messenger |
| Hébergement | Docker (image multi-étapes : dev et production), Traefik devant, e-mails par Resend |

Le code est rangé par domaine dans `src/` :

| Dossier | Rôle |
| --- | --- |
| `Account` | comptes, connexion, mot de passe oublié |
| `Library` | titres, albums, artistes, favoris |
| `Playlist` | playlists |
| `Playback` | lecture : flux audio, file d'attente, reprise |
| `History` | écoutes et « Mes écoutes » |
| `Import` | recherche, téléchargement (yt-dlp), pochettes, nettoyage des titres |
| `Subsonic` | l'API OpenSubsonic, pour les applications de musique (écouter, envoyer les écoutes et les favoris) |
| `Announcement` | annonces |
| `Admin` | administration |
| `Shared` | ce qui sert partout |

## Lancer en local

Il faut Docker et `make`.

```bash
cp .env.exemple .env                 # puis remplir les mots de passe et APP_SECRET
make build                           # construit l'image et démarre app, worker, base et Mailpit
make composer c="install"
make console c="importmap:install"
make console c="doctrine:migrations:migrate"
make console c="app:user:create moi@exemple.fr Moi motdepasse --admin"
```

- L'application : http://localhost:8083
- Les e-mails envoyés en dev (liens de mot de passe) : http://localhost:8025
- `make` seul liste les raccourcis : logs, shell, console, client SQL, worker…

Les commandes passent par `-u www-data` : les fichiers créés dans le conteneur appartiennent à ton utilisateur.

## Tester

```bash
make test                            # tout, en quelques secondes
make test c="--filter Subsonic"      # une partie
```

Les tests ont leur base (`unison_test`, créée toute seule) : celle du dev n'est jamais touchée, et rien n'est téléchargé. Chaque page du site y est ouverte, avec une bibliothèque pleine puis vide ; viennent ensuite la connexion, le lecteur, les écoutes, les favoris, les imports et les applications de musique.

## En production

Tout est décrit dans [deploy/README.md](deploy/README.md) : la stack Docker du serveur, ses secrets, la mise à jour sur un tag (`git checkout v2.x.y` puis `update.sh`), la sauvegarde et la restauration.

## Versions

Une version mineure par fonctionnalité (`v2.24.0` les annonces, `v2.25.0` les statistiques de l'admin…), un tag annoté pour chacune ; la production suit les tags.
