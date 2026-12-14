# ADR 0002 : Déclinaisons d’images / Image variants

Statut / Status: chantier approuvé le 14/12/2026, implémentation progressive / approved workstream, incremental implementation.

## FR

Documents possède la génération et le cycle de vie des déclinaisons, sans rattachement métier ni accès privé générique. L’original demeure immuable, y compris son nom physique, sa visibilité et son empreinte. Les métadonnées éditoriales et les preuves Contents ne sont pas modifiées. Les variantes héritent de la visibilité et des autorisations de l’original ; aucun déplacement vers public.

Les quatre identifiants natifs sont `thumbnail`, `list`, `cover`, `modal` ; `original` est toujours disponible et ne peut pas être désactivé. Valeurs initiales proposées : 160×160, 480×360, 1600×900, 1920×1080 ; les quatre sont actifs par défaut. Limites initiales proposées : 6000×6000 pixels, 10 Mio. Chaque dimension et le poids sont configurables dans le panneau Documents de Settings, réservé strictement à ROLE_DEV côté serveur. Les politiques métier peuvent imposer des contraintes plus strictes. Aucune confirmation ne contourne une limite d'importation ou de sécurité.

Décision de mise en œuvre à qualifier : dimensions orientées EXIF, seuil minimal sur les deux axes pour chaque preset actif, conservation des proportions par ajustement dans le rectangle sans recadrage ni agrandissement. Si un axe est insuffisant, avertissement listant les presets concernés ; après confirmation explicite, ces presets référencent l’original sans copie. Une taille exacte référence également l’original, sans avertissement. Un preset désactivé n’est ni généré ni proposé, et ne déclenche pas d’alerte. La désactivation ne supprime pas immédiatement les fichiers existants. La régénération et le nettoyage explicites appartiennent à CLI/Tooling et repartent de l’original. Les URL publiques restent résolues par le contrat existant.

Le premier lot fournit uniquement ImagePolicy et ImageImportPlan, fonctions pures testables avec des dimensions et tailles déjà validées. Plafonds de validation technique provisoires : 32768 px par axe et 256 Mio ; ils ne sont pas des garanties de décodage. Aucun réglage persistant, endpoint, génération, téléchargement confirmé ni nouvelle dépendance n’est activé. À qualifier avant raccordement : validation binaire bornée, limites mémoire/pixels, orientation EXIF, transparence, formats animés, codecs disponibles sur les hôtes, cohérence DB/fichiers, reprise après interruption, suppression et régénération concurrentes, contrôle ROLE_DEV et traductions natives.

## EN

Documents owns variant generation and lifecycle, not business relations or generic private access. Originals remain immutable, including physical name, visibility and hash. Contents editorial metadata and evidence are unchanged. Variants inherit original visibility and authorization and never move to public.

The four native identifiers are thumbnail, list, cover and modal; original is always available and cannot be disabled. Proposed initial dimensions are 160×160, 480×360, 1600×900 and 1920×1080, all active by default. Proposed import limits are 6000×6000 pixels and 10 MiB. Dimensions and byte limits are configurable in the Documents Settings panel, enforced as ROLE_DEV server-side. Business policies may be stricter. Confirmation never bypasses import or security limits.

Implementation decision to qualify: use EXIF-oriented dimensions, require both axes to meet each active preset, fit proportionally inside the rectangle without cropping or enlargement. If either axis is insufficient, warn about affected presets; explicit confirmation makes those presets reference the original without copying. An exact-size preset also references the original without warning. Disabled presets are not generated or offered and never trigger warnings. Disabling does not immediately delete existing files. Explicit regeneration and cleanup belong to CLI/Tooling and use the original. Public URLs retain the existing contract.

The first lot supplies only pure, testable ImagePolicy and ImageImportPlan with already verified dimensions and bytes. Provisional technical configuration bounds are 32768 px per axis and 256 MiB, not decoding guarantees. No persisted settings, endpoint, generation, confirmed upload or new dependency is activated. Qualification before integration includes bounded binary validation, pixel/memory limits, EXIF orientation, transparency, animation, host codecs, DB/file consistency, interruption recovery, concurrent deletion/regeneration, ROLE_DEV checks and native translations.
