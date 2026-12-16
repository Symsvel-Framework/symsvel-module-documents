# Documents

## FR : administration

Documents fournit des services et des composants aux modules de votre application. Il n'ajoute pas de bibliothèque documentaire globale, de menu d'administration ni de droit d'accès universel. Les fichiers associés à une fiche sont gérés depuis le module qui possède cette fiche ; ses permissions déterminent qui peut les consulter, les ajouter ou les supprimer.

- Un document public est destiné à une diffusion directe sur le web. Toute personne disposant de son URL peut y accéder.
- Un document privé est accessible uniquement par les fonctionnalités autorisées du module métier. La connaissance d'un identifiant ne confère aucun droit.
- Les limites de taille, les formats acceptés, les règles de remplacement, de suppression et de conservation dépendent de la fonctionnalité métier.
- Une suppression ou un retrait d'accès ne peut pas effacer une copie déjà téléchargée.

En cas d'erreur, ne contournez pas les permissions et ne relancez pas aveuglément une opération dont le résultat est incertain. Relevez l'opération et le contexte, puis contactez le responsable technique. Ne transmettez pas de jeton d'authentification ni de contenu confidentiel dans un ticket.

L'administration technique du stockage et la réconciliation des opérations interrompues relèvent de l'opérateur du projet, pas d'un écran BO générique. Il n'existe pas de purge automatique des fichiers orphelins.

Statut : module en qualification avant promotion dans le socle.

## EN: administration

Documents provides services and components to your application's modules. It adds no global document library, administration menu or universal access permission. Files attached to a record are managed in the module that owns that record; its permissions decide who can view, add or delete them.

- A public document is intended for direct web distribution. Anyone with its URL can access it.
- A private document is available only through authorized business features. Knowing an identifier grants no access.
- Size limits, allowed formats, replacement, deletion and retention policies depend on the business feature.
- Deletion or access withdrawal cannot erase a previously downloaded copy.

On failure, do not bypass permissions or blindly retry an operation with an uncertain outcome. Record the operation and context and contact the technical operator. Never include authentication tokens or confidential file contents in a support ticket.

Technical storage administration and recovery of interrupted operations belong to the project operator, not a generic BO screen. There is no automatic orphan purge.

Status: module under qualification before distribution.


FR : DocumentSelector présente les documents en cartes, avec miniature facultative si le consommateur fournit loadPrivatePreview et maxPreviewBytes. DocumentViewer thumbnail limite le rendu aux images, attend l'intersection avec la fenêtre avant lecture privée et conserve les validations et la révocation des blobs. Les PDF et autres fichiers du sélecteur restent des cartes sans aperçu. Les actions partagées utilisent les classes natives BO lorsqu'elles existent et des styles de repli portables pour App/Front ; parité des sources conservée. EN: DocumentSelector displays document cards with optional thumbnails when the consumer provides loadPrivatePreview and maxPreviewBytes. DocumentViewer thumbnail is image-only, waits for viewport intersection before private loading and retains blob validation and revocation. PDFs and other selector files remain cards without previews. Shared actions use native BO classes where available and portable App/Front fallback styles; source parity is preserved.

FR : les formats d’images configurables dans Settings sont en cours de développement. Aucun écran de paramétrage ni changement de comportement des uploads existants dans ce lot préparatoire. EN: configurable image formats in Settings are under development. No settings screen or change to existing upload behaviour in this preparatory lot.

FR : la configuration sera enregistrée en une opération atomique, pas en champs indépendants. Aucun réglage BO n’est encore activé. EN: the configuration will be saved as one atomic operation, not independent fields. No BO settings are enabled yet.

FR : le paramètre natif de configuration est préparé, mais non activé avant qualification du panneau ROLE_DEV et de son contrôle d'accès. EN: native configuration parameter is prepared but not enabled until the ROLE_DEV panel and its authorization are qualified.

FR : le point d'administration dédié des formats d’images est en qualification dans la branche de développement. Même un administrateur disposant des ACL Settings ne peut y accéder sans ROLE_DEV. Le panneau BO n'est pas encore livré ; aucun changement des imports existants.
EN: dedicated image format administration is being qualified on the development branch. Even administrators with Settings ACLs cannot access it without ROLE_DEV. The BO panel has not yet been delivered; existing imports remain unchanged.

## Formats d’images / Image formats

FR : dans la branche de qualification, le développeur accède au panneau Formats d’images dans Settings (ROLE_DEV et ACL Settings obligatoires). Les limites d’import et les quatre formats sont enregistrés ensemble. Le poids est exprimé en Mio. En cas de conflit, recharger les paramètres enregistrés avant toute nouvelle modification ; ce rechargement abandonne le brouillon local. Désactiver un format ne supprime pas les fichiers existants. La génération et l’application aux imports ne sont pas encore activées.

EN: on the qualification branch, developers access Image formats in Settings (ROLE_DEV and Settings ACLs required). Import limits and all four formats are saved together. File size is expressed in MiB. On conflict, reload saved settings before editing again; reload discards the local draft. Disabling a format does not delete existing files. Generation and application to uploads are not yet enabled.

FR : analyse préalable des en-têtes en cours de qualification ; aucune modification du comportement des imports. Les limites de sécurité du décodeur seront indépendantes des dimensions configurables et ne pourront pas être contournées par une confirmation.
EN: preliminary image header inspection is being qualified; existing import behaviour remains unchanged. Decoder safety limits will be independent of configurable dimensions and cannot be bypassed by confirmation.

FR : qualification technique des orientations JPEG et des codecs natifs en cours. Les originaux et animations ne sont pas modifiés ; aucune génération de déclinaison n’est encore activée.
EN: technical qualification of JPEG orientations and native codecs is underway. Originals and animations remain unchanged; variant generation is not enabled yet.

FR : détection préparatoire des animations PNG, GIF et WebP, sans transformation ni modification des imports. Une image animée ou dont le caractère fixe n’est pas établi ne peut pas être traitée par le futur générateur fixe. Le devenir des animations dans les fonctionnalités métier reste à décider.
EN: preliminary PNG, GIF and WebP animation detection, without transformation or upload changes. Animated images or images whose still status cannot be established cannot be processed by the future still generator. Business handling of animation remains to be decided.

FR : les limites éditables de dimensions et de poids ne garantissent pas qu’une image puisse être traitée sur un hôte donné. Un budget technique indépendant de pixels et de mémoire est en cours de qualification ; les plafonds définitifs ne sont pas encore fixés. Aucun changement des imports existants.
EN: editable dimension and weight limits do not guarantee that an image can be processed on a particular host. Independent technical pixel and memory budgets are being qualified; final ceilings are not yet set. Existing uploads remain unchanged.

FR : banc de qualification GD isolé sous Linux ajouté à la CI pour mesurer les ressources consommées. Ses plafonds ne sont pas ceux des installations en production ; aucun changement d’import ni de prérequis serveur.
EN: an isolated Linux GD resource qualification bench is added to CI. Its limits are not production defaults; no upload or server prerequisite changes.

FR : qualification structurelle JPEG fixe (standard et progressif) en cours ; les fichiers multipictures ou ambigus restent exclus du futur traitement fixe tant qu'ils ne sont pas qualifiés. Aucun changement de comportement des imports.
EN: still JPEG structural qualification (baseline and progressive) underway; multipicture or ambiguous files remain excluded from future still processing until qualified. No upload behaviour change.

FR : qualification préparatoire du conteneur AVIF fixe et des déclarations de séquence. Les éléments de transparence ne sont pas considérés comme des trames d'animation. Les conteneurs ambigus restent exclus du futur traitement fixe jusqu'à qualification. Aucun changement des imports existants.
EN: preliminary still AVIF container and sequence declaration qualification. Transparency items are not treated as animation frames. Ambiguous containers remain excluded from future still processing until qualified. Existing uploads unchanged.

FR : qualification des huit transformations d'orientation et de la transparence. Certaines métadonnées non qualifiées (XMP, EXIF hors JPEG et propriétés AVIF) empêchent provisoirement le futur traitement fixe ; aucun changement des imports existants. Les originaux ne sont pas modifiés.
EN: qualification of all eight orientation transforms and transparency. Unqualified metadata (XMP, non-JPEG EXIF and AVIF properties) provisionally prevent future still processing; existing uploads are unchanged. Originals are not modified.

FR : qualification préparatoire des AVIF fixes sans rotation, miroir ou recadrage déclaré, y compris transparence alpha. Les AVIF aux propriétés non qualifiées restent exclus du futur générateur, sans changement des imports actuels.
EN: preliminary qualification of still AVIF without declared rotation, mirror or crop, including alpha transparency. AVIF with unqualified properties remains excluded from the future generator; current uploads unchanged.

FR : garde-fou préparatoire de concurrence locale pour les traitements d'images, sans activation dans les imports. Le futur traitement ne devra pas saturer les ressources par des décodages simultanés ; le périmètre d'admission et les limites effectives restent à qualifier.
EN: preliminary local image-processing concurrency guard, not enabled for imports. Future processing must avoid saturating resources through simultaneous decodes; admission scope and effective limits remain to qualify.

FR : qualification expérimentale sous Linux des plafonds natifs d'un processus de traitement dédié. Aucun paramètre ni prérequis nouveau imposé en production ; aucun changement des imports existants.
EN: experimental Linux qualification of native dedicated processing-process ceilings. No new production settings or requirements; existing uploads unchanged.

FR : supervision expérimentale du processus de traitement, sans activation dans les imports. Les erreurs et délais de traitement sont traduits ; aucune sortie technique brute ne doit être affichée.
EN: experimental processing-process supervision, not enabled for imports. Processing errors and timeouts are translated; raw technical output must not be displayed.

FR : qualification préparatoire de l'espace de travail protégé des déclinaisons, avec contrôle d'intégrité et nettoyage explicite après traitement. Aucun média public ni changement des imports existants.
EN: preliminary qualification of the protected variant workspace, integrity checks and explicit post-processing cleanup. No public media or change to existing uploads.

FR : premier générateur physique expérimental des seules déclinaisons nécessaires, sans recadrage ni agrandissement, original inchangé. Les limites de sortie et le choix final des codecs restent à qualifier ; aucune activation des imports.
EN: first experimental physical generator for required variants only, without crop or upscale, unchanged original. Output limits and final codec choice remain to qualify; imports not enabled.

## Images de couverture et galerie / Cover images and gallery

FR : le panneau Formats d'images distingue désormais les limites d'import communes, la largeur maximale de couverture (1920 px par défaut) et les quatre déclinaisons configurables de galerie. Une couverture conserve ses proportions, n'est jamais agrandie et ne génère au plus qu'une déclinaison ; les galeries gardent les quatre presets. La largeur de couverture est indépendante du preset Cover de galerie. Les paramètres restent réservés au ROLE_DEV et ne régénèrent pas automatiquement les fichiers. Le traitement par usage n'est pas encore raccordé aux imports.

EN: the Image formats panel now separates shared import limits, maximum cover-image width (1920 px default), and four configurable gallery variants. Cover images preserve their aspect ratio, are never enlarged and generate at most one variant; galleries retain the four presets. Cover-image width is independent of the gallery Cover preset. Settings remain ROLE_DEV-only and never automatically regenerate files. Usage-specific processing is not yet connected to imports.

FR : qualification de bout en bout en CI Linux des profils galerie et couverture dans un processus de génération distinct. Aucun changement de comportement des imports ni publication activée.
EN: end-to-end Linux CI qualification of gallery and cover profiles in a separate generation process. No change to upload behavior or enabled publication.

FR : le banc de génération contrôle maintenant un manifeste complet de tâche avant collecte des images ; un résultat partiel ou incohérent ne constitue jamais une génération réussie. Imports inchangés.
EN: generation bench now checks a complete job manifest before collecting images; partial or inconsistent results never constitute successful generation. Uploads unchanged.

FR : les refus fonctionnels du worker expérimental réutilisent les messages natifs FR/EN (dimensions, animation, confirmation, limites). Aucun diagnostic libre n'est affiché ; la qualification runtime reste ouverte.
EN: experimental worker functional refusals reuse native FR/EN messages (dimensions, animation, confirmation, limits). No free-form diagnostic is displayed; runtime qualification remains open.

FR : qualification expérimentale en deux phases : préflight des formats et avertissements, puis génération après vérification de la cohérence source/configuration/usage. Une modification impose de revérifier l'image. Aucun changement des imports existants.
EN: experimental two-phase qualification: format and warning preflight, then generation after checking source/configuration/usage consistency. A change requires checking the image again. Existing uploads unchanged.

FR : le worker expérimental est lancé avec un environnement minimal, sans hériter des variables du Back. Le PHP CLI doit disposer de ses extensions via sa configuration système ; aucun rétablissement automatique de variables sensibles. Aucune activation des imports.
EN: experimental worker starts with a minimal environment, without inheriting Back variables. PHP CLI must provide extensions through its system configuration; no automatic restoration of sensitive variables. Imports not enabled.

FR : le point d'entrée natif Documents est distribué avec le module et testé sans Kernel Back. Aucun nouveau paramètre utilisateur, aucune activation des imports.
EN: native Documents entry point is distributed with the module and tested without Back Kernel. No new user setting or upload activation.

FR : orchestration interne des deux phases et vérification du PHP CLI sous environnement minimal. Aucun changement de configuration utilisateur ni activation des imports ; qualification de l'hébergement encore requise.
EN: internal orchestration of both phases and PHP CLI check under minimal environment. No user configuration changes or upload activation; hosting qualification still required.

FR : les tâches d'image résiduelles peuvent être inventoriées et inspectées par la primitive de maintenance interne. L'abandon est explicite et exige arrêt complet des écritures, volume correct et empreinte de l'inspection ; aucun nettoyage automatique ni promotion de résultat. L'intégration CLI/Tooling reste à livrer.
EN: residual image jobs can be listed and inspected by the internal maintenance primitive. Explicit abandonment requires complete writer quiescence, correct volume and inspection fingerprint; no automatic cleanup or result promotion. CLI/Tooling integration remains to deliver.

FR : les métadonnées natives de génération séparent galerie et couverture, conservent les réglages historiques et référencent l'original sans duplication. Les générations restent privées dans ce lot ; aucun changement des imports ou suppression automatique.
EN: native generation metadata separates gallery and cover, retains historical settings and references the original without duplication. Generations remain private in this lot; no upload changes or automatic deletion.

FR : les déclinaisons privées d'un original existant sont écrites sans écrasement et contrôlées avant promotion atomique. Un incident conserve la génération pending et ses preuves ; ne pas promouvoir ses dérivés individuellement ni relancer à l'aveugle. La récupération opérateur complète n'est pas encore livrée et les imports existants ne sont pas modifiés.
EN: private derivatives of an existing original are written without overwrite and checked before atomic promotion. An incident retains pending generation and evidence; do not promote derivatives individually or retry blindly. Complete operator recovery is not yet delivered and existing uploads are unchanged.

FR : en maintenance, une génération privée interrompue peut être inspectée et explicitement finalisée si tous les fichiers sont vérifiés. Son abandon transfère les dérivés aux intentions de suppression natives, sans supprimer les fichiers ; les fichiers suspects sont conservés. Ne jamais interpréter un fichier non visible comme une absence vérifiée. Le pilotage CLI/Tooling reste à livrer.
EN: in maintenance, an interrupted private generation may be inspected and explicitly finalized when all files are verified. Abandonment transfers derivatives to native deletion intents without deleting files; suspect files are retained. Never interpret a non-visible file as verified absence. CLI/Tooling orchestration remains to deliver.

FR : le retrait d'une génération privée finalisée est une décision de maintenance explicite. L'original et les autres générations restent inchangés. Toute référence active ou historique doit être vérifiée par le consommateur ; les FK restrictives protègent les références déclarées. Les dérivés sont transférés au journal natif avant suppression physique. Pas de nettoyage automatique ni de changement des imports.
EN: retiring a completed private generation is an explicit maintenance decision. Original and other generations remain unchanged. Consumers must verify every active/historical reference; restrictive FKs protect declared references. Derivatives transfer to the native journal before physical deletion. No automatic cleanup or upload changes.

FR : chaque génération conserve la version de son plan avec ses réglages historiques. Une version non reconnue est refusée ; aucun recalcul automatique avec un autre contrat. Aucun changement des formats actuels.
EN: each generation retains its plan version with historical settings. Unrecognized versions are rejected; no automatic recalculation under another contract. Current formats unchanged.

FR : lorsqu'une image est trop petite pour certaines déclinaisons, le service interne retourne un avertissement sans créer de dérivé. Les images sans avertissement suivent directement le traitement. Le raccordement au BO, le consentement et l'annulation restent à livrer côté module consommateur ; les limites de sécurité ne peuvent pas être contournées.
EN: when an image is too small for some variants, the internal service returns a warning without creating derivatives. Images without warnings proceed directly. BO wiring, consent and cancellation remain to be delivered by the consuming module; safety limits cannot be bypassed.

FR : chaque tentative métier pourra conserver à l'avance l'identifiant exact de génération, pour faciliter la reprise d'un traitement interrompu. Ne pas relancer une tentative à l'aveugle. Aucun changement visible de l'import dans ce lot.
EN: each business attempt can retain its exact generation ID in advance to support interrupted processing recovery. Never blindly retry an attempt. No visible upload change in this lot.

FR : la préparation interne du retrait groupé conserve les octets tant que la transaction métier n'est pas validée. La suppression depuis le BO et sa reprise coordonnée restent à raccorder ; aucune nouvelle fonctionnalité visible.
EN: internal grouped withdrawal staging preserves bytes until the business transaction commits. BO deletion and coordinated recovery still need integration; no new visible feature.

FR : une suppression groupée pourra acquitter chaque intention native atomiquement avec l'avancement métier, après effacement physique réussi. Un fichier manquant reste à réconcilier en maintenance ; aucun effacement automatique sur absence de métadonnées. Le raccordement Contents reste à livrer.
EN: grouped deletion can acknowledge each native intent atomically with business progress after successful physical removal. Missing files require maintenance reconciliation; no automatic deletion based on absent metadata. Contents wiring remains to deliver.

FR : les limites techniques du traitement d'images sont une configuration serveur distincte des tailles éditoriales ROLE_DEV. Aucun plafond de production implicite ; les huit variables documentées côté développeur devront être qualifiées sur l'hôte réel avant activation. Les dérivés ne servent jamais d'originaux. Aucun nouvel endpoint d'import dans ce lot.
EN: technical image-processing limits are server configuration distinct from ROLE_DEV editorial sizes. No implicit production ceiling; the eight variables in developer documentation require actual host qualification before activation. Derivatives never serve as originals. No new upload endpoint in this lot.

FR : premier contrat interne de projection statique d'un dérivé, sans exposer l'original privé. Le raccordement métier, retrait et récupération restent nécessaires avant mise en service. Les représentations au format original devront être réencodées ; le CDN ne doit jamais exposer de clé privée.
EN: first internal static derivative projection contract, without exposing private original. Business wiring, withdrawal and recovery remain before activation. Original-size representations must be re-encoded; CDN must never expose private keys.

FR : retrait natif des projections publiques préparé sans effacer les originaux ou dérivés privés. Une republication doit utiliser une nouvelle URL. Les caches externes peuvent conserver des octets après retrait de l'origine. Le raccordement au cycle éditorial et la récupération via Tooling restent à livrer.
EN: native public projection withdrawal staged without deleting private originals or variants. Republication requires a fresh URL. External caches may retain bytes after origin withdrawal. Editorial lifecycle wiring and Tooling recovery remain to deliver.

FR : lorsqu'un format utilise les dimensions originales, une future publication pourra utiliser une représentation réencodée unique, sans copier directement le fichier privé. Le worker applique les mêmes limites techniques et la confirmation existante. Le raccordement au stockage public reste à livrer.
EN: when a format uses original dimensions, future publication can use one re-encoded representation instead of copying the private source. Worker applies the same technical limits and retained confirmation. Public storage wiring remains to deliver.

FR : les formats utilisant l'original partagent une seule représentation publique réencodée par génération. L'original privé reste intact et aucun fichier privé supplémentaire permanent n'est nécessaire. Le cycle de publication éditoriale reste à raccorder.
EN: formats referring to original share one re-encoded public representation per generation. Private original remains intact with no permanent extra private file. Editorial publication lifecycle still requires wiring.
