# Documents

Documentation développeur.

## Traductions Svelte

Pour chaque scope Svelte du module (bo, app, front), placer les dictionnaires dans `<scope>/src/lib/translations/<lang>.ts` uniquement si des libellés sont nécessaires. Format obligatoire : `export default {"title":"Texte"} as const;` (objet JSON strict, pas de code TypeScript exécuté par Tooling). Clé publique : `<scope>.documents.<key>`. Tooling déploie les fichiers sous `<scope>/src/lib/translations/documents/<lang>.ts`, puis Languages persiste les clés après migrations. Le dossier initial est vide ; ne pas inventer de clés.

## Statut / Status

FR : module en développement, non intégré au socle distribué. Les futurs services couvriront les documents publics et privés ; les relations et autorisations restent à la charge des modules métier. Le contrat PHP de création et de lecture est en qualification ; aucun endpoint HTTP générique n'est disponible.

EN: module under development, not included in the distributed framework. Future services cover public and private documents; business modules own relationships and authorization. The PHP creation and read contract is being qualified; no generic HTTP endpoint is available.

## Création et lecture / Creation and reading

FR : DocumentService accepte un UploadedFile (upload) ou un flux fourni par le serveur (store), une DocumentVisibility public/private, une UploadPolicy MIME => extension et limite en octets, et éventuellement un modèle de dossier avec variables. Il génère une clé opaque, réserve les métadonnées, écrit les octets et vérifie leur intégrité avant de rendre le document disponible. Les modules métier vérifient les autorisations avant tout appel et possèdent les relations. Appeler la création hors transaction métier englobante. find retourne uniquement les documents disponibles ; openRead retourne un flux à fermer par l'appelant ; publicUrl refuse les documents privés. Les fichiers publics sont limités dans cette première étape aux types JPEG, PNG, GIF, WebP, AVIF, PDF et texte brut avec extensions correspondantes ; la liste définitive des formats exposables et la configuration serveur restent à qualifier. Les URL publiques sont directement accessibles dès la publication physique et ne sont pas un contrôle d'accès. Le service n'est pas encore raccordé automatiquement au conteneur du projet ; reprise, suppression et réponse HTTP restent à implémenter.

EN: DocumentService accepts an UploadedFile (upload) or a server-provided stream (store), a public/private DocumentVisibility, an UploadPolicy MIME => extension and byte limit, and optionally a folder template with variables. It generates an opaque key, reserves metadata, writes bytes and checks integrity before making the document available. Business modules authorize all calls and own relationships. Call creation outside an enclosing business transaction. find returns available documents only; openRead returns a stream the caller must close; publicUrl rejects private documents. Public files are initially restricted to JPEG, PNG, GIF, WebP, AVIF, PDF and plain text with matching extensions; the final public allowlist and server configuration remain to be qualified. Public URLs are directly accessible as soon as physical publication occurs and are not access control. Automatic project container wiring, recovery, deletion and HTTP responses are pending.
