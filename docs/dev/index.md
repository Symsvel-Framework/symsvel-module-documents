# Documents

Documentation développeur.

## Traductions Svelte

Pour chaque scope Svelte du module (bo, app, front), placer les dictionnaires dans `<scope>/src/lib/translations/<lang>.ts` uniquement si des libellés sont nécessaires. Format obligatoire : `export default {"title":"Texte"} as const;` (objet JSON strict, pas de code TypeScript exécuté par Tooling). Clé publique : `<scope>.documents.<key>`. Tooling déploie les fichiers sous `<scope>/src/lib/translations/documents/<lang>.ts`, puis Languages persiste les clés après migrations. Le dossier initial est vide ; ne pas inventer de clés.

## Statut / Status

FR : module en développement, non intégré au socle distribué. Les futurs services couvriront les documents publics et privés ; les relations et autorisations restent à la charge des modules métier. Le contrat PHP de création et de lecture est en qualification ; aucun endpoint HTTP générique n'est disponible.

EN: module under development, not included in the distributed framework. Future services cover public and private documents; business modules own relationships and authorization. The PHP creation and read contract is being qualified; no generic HTTP endpoint is available.

## Création et lecture / Creation and reading

FR : DocumentService accepte un UploadedFile (upload) ou un flux fourni par le serveur (store), une DocumentVisibility public/private, une UploadPolicy MIME => extension et limite en octets, et éventuellement un modèle de dossier avec variables. Il génère une clé opaque, réserve les métadonnées, écrit les octets et vérifie leur intégrité avant de rendre le document disponible. Les modules métier vérifient les autorisations avant tout appel et possèdent les relations. Appeler la création hors transaction métier englobante. find retourne uniquement les documents disponibles ; openRead retourne un flux à fermer par l'appelant ; publicUrl refuse les documents privés. Les fichiers publics sont limités dans cette première étape aux types JPEG, PNG, GIF, WebP, AVIF, PDF et texte brut avec extensions correspondantes ; la liste définitive des formats exposables et la configuration serveur restent à qualifier. Les URL publiques sont directement accessibles dès la publication physique et ne sont pas un contrôle d'accès. Le service n'est pas encore raccordé automatiquement au conteneur du projet ; le raccordement de la reprise à Tooling et la réponse HTTP restent à implémenter.

EN: DocumentService accepts an UploadedFile (upload) or a server-provided stream (store), a public/private DocumentVisibility, an UploadPolicy MIME => extension and byte limit, and optionally a folder template with variables. It generates an opaque key, reserves metadata, writes bytes and checks integrity before making the document available. Business modules authorize all calls and own relationships. Call creation outside an enclosing business transaction. find returns available documents only; openRead returns a stream the caller must close; publicUrl rejects private documents. Public files are initially restricted to JPEG, PNG, GIF, WebP, AVIF, PDF and plain text with matching extensions; the final public allowlist and server configuration remain to be qualified. Public URLs are directly accessible as soon as physical publication occurs and are not access control. Automatic project container wiring, Tooling recovery integration and HTTP responses are pending.

## Copie et suppression / Copy and deletion

FR : copy(id, policy, folder, variables) crée un document indépendant de même visibilité après validation et contrôle de l'intégrité de l'original. delete(id) supprime les métadonnées et le fichier après autorisation métier, détachement des relations et vérification des obligations de conservation. Utiliser des clés étrangères restrictives pour les relations métier. Appeler hors transaction englobante. Une DocumentDeletionException signale un résultat à vérifier avant toute relance ; le framework conserve une intention de suppression durable lorsqu'elle a été enregistrée. La disparition d'une URL publique n'annule pas les copies déjà distribuées.

EN: copy(id, policy, folder, variables) creates an independent document with the same visibility after validation and source integrity checks. delete(id) removes metadata and bytes after business authorization, relationship detachment and retention checks. Use restrictive foreign keys for business links. Call outside an enclosing transaction. DocumentDeletionException signals an outcome to inspect before retrying; the framework retains a durable deletion intent if it was recorded. Removing a public URL does not revoke already distributed copies.
