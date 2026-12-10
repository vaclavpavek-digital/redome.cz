<?php
defined('REDOME_CONTACT_BOOT') || die('Direct access forbidden');
/**
 * Veřejná konfigurace backendu kontaktního formuláře.
 * Nic z toho není secret – vše v gitu.
 *
 * Příjemce směrujeme podle prostředí:
 *   - produkce (www.redome.cz) → redome@redome.cz
 *   - stage (nahled.redome.cz) + lokál → jsem@vaclavpavek.cz
 *     (stage e-maily chodí dodavateli na debug, ne zákazníkovi)
 */
return [
    'mail' => [
        'to' => IS_PRODUCTION ? 'redome@redome.cz' : 'jsem@vaclavpavek.cz',
    ],
];
