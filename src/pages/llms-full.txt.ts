import type { APIRoute } from 'astro';
import { getCollection } from 'astro:content';
import { SITE, CONTACT, CONTACT_SECONDARY } from '~/lib/site';

/**
 * llms-full.txt – kompletní obsah všech stránek a služeb v jednom Markdown
 * souboru. Pro LLM nástroje, které chtějí ingestovat celý web najednou.
 *
 * Zahrnuje:
 *   - pages collection (Co je Reiki, O nás, GDPR, Třezalkový olej, Dračí krev)
 *   - services collection (Reiki, Dornova metoda, Breussova masáž)
 *   - masters collection (Karel Háněl, Monika Bišická)
 *   - stories collection (klientské příběhy)
 *   - statické stránky (Kontakty, Reiki mistři, Příběhy z praxe)
 */
export const GET: APIRoute = async () => {
  const pages = (await getCollection('pages')).sort((a, b) => a.data.order - b.data.order);
  const services = (await getCollection('services')).sort((a, b) => a.data.order - b.data.order);
  const masters = (await getCollection('masters')).sort((a, b) => a.data.order - b.data.order);
  const stories = (await getCollection('stories')).sort((a, b) => a.data.order - b.data.order);

  const out: string[] = [`# ${SITE.name}`, '', `> ${SITE.description}`, '', '---', ''];

  for (const page of pages) {
    out.push(`## ${page.data.title}`, '', page.body ?? '', '', '---', '');
  }

  for (const service of services) {
    out.push(
      `## Služba: ${service.data.title}`,
      '',
      `_${service.data.summary}_`,
      '',
      service.body ?? '',
      '',
      '---',
      ''
    );
  }

  // Statická stránka „Reiki mistři" + obsah profilů mistrů.
  out.push('## Reiki mistři', '');
  for (const master of masters) {
    out.push(`### ${master.data.name}`, '', `_${master.data.role}_`, '', master.body ?? '', '');
  }
  out.push('---', '');

  // Statická stránka „Příběhy z praxe" + obsah klientských příběhů.
  out.push('## Příběhy z praxe', '');
  for (const story of stories) {
    out.push(story.body ?? '', '');
    if (story.data.author) {
      out.push(`— _${story.data.author}_`, '');
    }
  }
  out.push('---', '');

  // Statická stránka „Kontakty" – ne v collection, ale LLM by ji měl mít.
  out.push(
    '## Kontakty',
    '',
    `**${CONTACT.person}** – ${CONTACT.phone}, ${CONTACT.email}`,
    '',
    `${CONTACT.address.street}, ${CONTACT.address.city} ${CONTACT.address.zip}`,
    '',
    `**${CONTACT_SECONDARY.person}** – ${CONTACT_SECONDARY.phone}, ${CONTACT_SECONDARY.email}`,
    '',
    '---',
    ''
  );

  return new Response(out.join('\n') + '\n', {
    headers: { 'Content-Type': 'text/plain; charset=utf-8' },
  });
};
