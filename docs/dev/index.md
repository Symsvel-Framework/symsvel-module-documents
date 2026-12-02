# Documents

Documentation développeur.

## Traductions Svelte

Pour chaque scope Svelte du module (bo, app, front), placer les dictionnaires dans `<scope>/src/lib/translations/<lang>.ts` uniquement si des libellés sont nécessaires. Format obligatoire : `export default {"title":"Texte"} as const;` (objet JSON strict, pas de code TypeScript exécuté par Tooling). Clé publique : `<scope>.documents.<key>`. Tooling déploie les fichiers sous `<scope>/src/lib/translations/documents/<lang>.ts`, puis Languages persiste les clés après migrations. Le dossier initial est vide ; ne pas inventer de clés.

## Statut / Status

FR : module en développement, non intégré au socle distribué. Les futurs services couvriront les documents publics et privés ; les relations et autorisations restent à la charge des modules métier. Aucun contrat d'upload ou téléchargement public n'est encore disponible.

EN: module under development, not included in the distributed framework. Future services cover public and private documents; business modules own relationships and authorization. No public upload or download contract is available yet.
