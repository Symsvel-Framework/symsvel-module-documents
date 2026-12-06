# Qualification et promotion / Qualification and promotion

## État vérifié / Verified baseline (2026-12-03)

| Dépôt / Repository | Révision / Revision | Qualification |
|---|---|---|
| Documents dev | [a78ec88](https://github.com/Symsvel-Framework/symsvel-module-documents/commit/a78ec88b741b8940d37e3fbbe1b3f8677218370d) | [QA 25](https://github.com/Symsvel-Framework/symsvel-module-documents/actions/runs/47067628212), 7/7 |
| Tooling [#88](https://github.com/Symsvel-Framework/symsvel-tooling/pull/88) | a5aac2b | [CI 1274](https://github.com/Symsvel-Framework/symsvel-tooling/actions/runs/47071375945), 5/5 |
| BO [#13](https://github.com/Symsvel-Framework/symsvel-bo/pull/13) | 615e524 | [CI 214](https://github.com/Symsvel-Framework/symsvel-bo/actions/runs/47082680770), 2/2 |
| Back [#56](https://github.com/Symsvel-Framework/symsvel-back/pull/56) | db82cd9 | [CI 635](https://github.com/Symsvel-Framework/symsvel-back/actions/runs/47085398492), 8 réussis / passed, 2 ignorés / skipped |

FR : ces résultats identifient les révisions qualifiées, non une release. Les PR d'intégration sont draft. QA Documents couvre quatre SGBD, les migrations, le cycle documentaire, cinq arrêts SIGKILL, Linux multi-identités et les composants dans les trois scopes. Tooling couvre le provisionnement et la récupération, y compris les refus d'identité, les masques POSIX et les verrous partagés. BO couvre le transport binaire et les composants. Back couvre Setup, Nginx, CD sans mutation du volume, assemblage natif et Chromium vers Back réel (SQLite). Deux jobs Back non concernés sont ignorés (assembled-mails, windows-installation). Le navigateur ne qualifie pas le login interactif/2FA, ni App, ni les quatre moteurs de bout en bout.

EN: these results identify qualified revisions, not a release. Integration PRs are draft. Documents QA covers four database engines, migrations, lifecycle, five SIGKILL interruptions, Linux split identities and components in all three scopes. Tooling covers provisioning and recovery including owner refusal, POSIX masks and shared locks. BO covers binary transport and components. Back covers Setup, Nginx, CD preserving the volume, native assembly and Chromium against actual Back (SQLite). Two unrelated Back jobs are skipped (assembled-mails, windows-installation). The browser flow does not qualify interactive login/2FA, App or all four engines end to end.

## Inspection et récupération / Inspection and recovery

FR : commandes Symfony sous backend, disponibles dans l'assemblage qualifié de Tooling et Documents. L'inspection est non destructive ; les résultats sont des observations, pas un verrou ni une preuve d'absence. Remplacer ID par l'identifiant exact (32 hexadécimaux). La liste fonctionne même si le volume n'est pas monté ; l'inspection détaillée exige le volume existant.

EN: Symfony commands run from backend, available in the qualified Tooling/Documents assembly. Inspection is non-destructive; results are observations, not locks or proof of absence. Replace ID with the exact 32-hex-character identifier. Listing works even if the volume is unmounted; detailed inspection requires the existing volume.

```sh
php bin/console symsvel:documents:recovery:status creation --limit=100 --locale=fr
php bin/console symsvel:documents:recovery:status deletion --limit=100 --locale=en
php bin/console symsvel:documents:recovery:status creation ID --locale=fr
php bin/console symsvel:documents:recovery:status deletion ID --locale=en
```

FR : avant toute mutation, sauvegarder et identifier la base et le volume, suspendre les déclenchements CD et vérifier qu'aucune livraison ne tourne, arrêter workers/cron et autres écrivains hors HTTP, qualifier la barrière HTTP native et les verrous existants. Exécuter avec l'identité documentaire. Les confirmations ne prouvent pas ces préconditions. Ne jamais retirer un marqueur CD ni modifier les permissions pour forcer la récupération. Le statut doit être réévalué sous ces conditions. Choisir une seule action adaptée à l'intention réelle.

EN: before any mutation, back up and identify the database and volume, suspend CD dispatch and verify no deployment is running, stop workers/cron and other non-HTTP writers, qualify the native HTTP gate and existing locks. Run under the document writing identity. Confirmation flags do not prove these prerequisites. Never remove a CD marker or change permissions to force recovery. Re-evaluate the status under these conditions. Choose only the action appropriate to the actual intent.

| Action | Condition FR / EN |
|---|---|
| recover-creation | Création pending vérifiée, taille et SHA-256 concordants / Verified pending creation, matching size and SHA-256 |
| discard-missing-creation | Absence physique confirmée indépendamment ; réservation uniquement / Independently confirmed missing bytes; reservation only |
| resume-deletion | Intention de suppression sans conflit, effacement à terminer / Non-conflicting deletion intent, deletion to finish |
| acknowledge-missing-deletion | Absence physique confirmée indépendamment / Independently confirmed missing bytes |

```sh
php bin/console symsvel:documents:recover recover-creation ID --writers-stopped --volume-confirmed --http-gate-confirmed --locale=fr
```

FR : les deux actions d'absence nécessitent en plus --absence-confirmed. Ne pas l'utiliser lorsque le stockage est illisible, indisponible ou simplement not_visible. Une corruption, un temporaire abandonné ou un orphelin sans journal nécessite une analyse séparée ; aucune purge automatique. La récupération ne recrée pas de relation métier. Après l'action, contrôler statut, contenu, disponibilité HTTP et documents indépendants avant de reprendre les écrivains et CD.

EN: both missing-file actions additionally require --absence-confirmed. Never use it when storage is unreadable, unavailable or merely not_visible. Corruption, abandoned staging files and unjournaled orphans require separate investigation; no automatic purge. Recovery does not recreate business relations. After action, check status, content, HTTP availability and unrelated documents before resuming writers and CD.

## Préparation de la promotion / Promotion prerequisites

- [ ] FR : coordination Mails/Maintenance, résolution des PR de promotion App #11 et CLI #25, une PR par dépôt. EN: coordinate Mails/Maintenance, resolve existing App #11 and CLI #25 promotion PRs, one PR per repository.
- [ ] FR : raccorder App au transport binaire natif et qualifier la session App, sans copier une seconde pile d'authentification. EN: connect App to native binary transport and qualify App session without a second auth stack.
- [ ] FR : raccorder CLI/Tooling, installation BO seule et complète, registre et recettes Flex, publication Satis et catalogue/ADR Back après autorisation de promotion. EN: connect CLI/Tooling, BO-only and full installation, registry and Flex recipes, Satis publication and Back catalogue/ADR after promotion authorization.
- [ ] FR : vérifier installation propre et mise à jour d'un projet existant, migrations des quatre moteurs et préservation de ses documents. EN: verify clean install and existing-project upgrade, four-engine migrations and preserved documents.
- [ ] FR : CI finales vertes sur les révisions effectivement intégrées, documentation FR/EN et CT validés par le mainteneur avant release. EN: final green CI on actually integrated revisions, FR/EN documentation and maintainer-approved CT before release.

## CT sur installation jetable / Disposable installation CT

FR : utiliser uniquement un projet de qualification et des fichiers sans données personnelles ; sauvegarder avant toute simulation d'incident. Cocher uniquement après exécution effective. Les tests de destruction et de déploiement interrompu ne doivent jamais viser un projet de production.

EN: use only a qualification project and files without personal data; back up before any fault simulation. Check only after actual execution. Destructive and interrupted-deployment tests must never target production.

| CT | Résultat attendu / Expected result |
|---|---|
| Setup local et production / local and production | Identité PHP réelle, volume frère persistant, URL facultative, aucun résidu de probe / Actual PHP identity, persistent sibling volume, optional URL, no probe residue |
| Identités / identities | Même propriétaire documentaire PHP/CLI, lecteur statique public seul, aucun accès protégé du déployeur distinct / Same PHP/CLI document owner, public-only static reader, no protected access by distinct deployer |
| Plateformes / platforms | Qualifier ancêtres, umask et ACL effectives sur les cibles macOS/Linux/NTFS utilisées / Qualify ancestors, umask and effective ACLs on used macOS/Linux/NTFS targets |
| HTTP public | Alias ou CDN direct, MIME correct, aucun script, aucun listing, aucun fichier privé ou interne exposé / Direct alias or CDN, correct MIME, no scripts, listings, private or internal exposure |
| BO/App | Auth réelle, session et permissions métier, upload, liste, sélection, aperçu raster/PDF, téléchargement, refus croisés, FR/EN / Real auth, session and business permissions, upload, list, selection, raster/PDF preview, download, cross-owner denials, FR/EN |
| Maintenance | Aucun document servi via API pendant exclusion technique ; reprise après libération des verrous / No API document served during technical exclusion; recovery after lock release |
| CD | Déploiement puis reprise d'une livraison interrompue ; volume et métadonnées indépendantes intacts / Deploy then resume interrupted delivery; unchanged volume and independent metadata |
| Réconciliation / recovery | Reprendre les intentions connues sous verrou, refuser absence non confirmée, préserver les fichiers corrompus et les documents indépendants / Recover known intents under lock, refuse unconfirmed absence, preserve corrupt and unrelated files |
| Sauvegarde/restauration / backup/restore | Restaurer ensemble base et volume dans un environnement isolé, vérifier taille, SHA-256, liens métier et accès / Restore database and volume together in isolation; check size, SHA-256, business links and access |

FR : S3, double sauvegarde automatique, fallback distant, Range, antivirus générique et GED ne font pas partie de cette V1. La sauvegarde opérationnelle reste nécessaire ; aucune garantie de durabilité après panne électrique n'est déduite des tests SIGKILL.

EN: S3, automatic dual saving, remote fallback, Range, generic malware scanning and full document management are outside this V1. Operational backups remain necessary; SIGKILL tests do not establish power-loss durability.

## Recette Flex / Flex recipe

FR : le modèle de recette Documents active uniquement DocumentsBundle dans tous les environnements. L'import Controller issu du squelette Module Maker est retiré : Documents ne possède aucune route générique ni répertoire Controller à importer. Aucun fichier de configuration d'infrastructure n'est copié. Le Setup reste propriétaire des variables de stockage ; le module métier possède ses routes. Le contrat est vérifié par la QA. L'index et le JSON aplati du catalogue Flex doivent être qualifiés et promus séparément ; le modèle dans ce dépôt ne publie rien.

EN: the Documents recipe template only activates DocumentsBundle in all environments. The Module Maker skeleton's Controller import is removed: Documents has no generic route or Controller directory to import. No infrastructure configuration file is copied. Setup owns storage variables; business modules own their routes. QA checks the contract. The Flex index and flattened recipe must be separately qualified and promoted; this repository template publishes nothing.


## Validation URL et lint des consommateurs / Consumer URL validation and lint

FR : le contrôle des URL publiques rejette toujours les caractères ASCII 0 à 32, DEL et l'antislash avant leur interprétation par URL. Le parcours de caractères remplace l'expression régulière incompatible avec la règle ESLint no-control-regex des hôtes, sans désactiver cette règle. Les tests navigateur couvrent chaque caractère interdit dans les trois scopes et les URL avec espace encodé. La QA Documents exécute également ESLint sur preview.ts dans chaque hôte assemblé.

EN: public URL validation still rejects ASCII codes 0 through 32, DEL and backslashes before URL parsing. Character iteration replaces the regular expression incompatible with the hosts' no-control-regex ESLint rule, without disabling it. Browser tests cover every forbidden character in all three scopes and encoded spaces. Documents QA also runs ESLint on preview.ts in each assembled host.
