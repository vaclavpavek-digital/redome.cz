<?php
defined('REDOME_CONTACT_BOOT') || die('Direct access forbidden');
/**
 * Veřejná konfigurace backendu kontaktního formuláře.
 * Nic z toho není secret – vše v gitu.
 */
return [
    'mail' => [
        // Všechna prostředí (produkce i stage i lokál) doručují na
        // schránku zákazníka. Testovací odeslání ze stage se tedy
        // projeví i tam – domluveno se zákazníkem.
        'to' => 'redome@redome.cz',
    ],
];
