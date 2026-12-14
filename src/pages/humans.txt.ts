import type { APIRoute } from 'astro';
import { SITE, CREDITS } from '~/lib/site';

/**
 * humans.txt – standard https://humanstxt.org/ – info o lidech za webem.
 * Statický endpoint; obsah se sestavuje z `CREDITS.authors` v `site.ts`,
 * takže změna týmu je na jednom místě. Odkaz v hlavičce všech stránek
 * (`<link rel="author">`) nasměruje standardní crawlery i humanstxt
 * extension na správné URL.
 */
export const GET: APIRoute = () => {
  const teamBlock = CREDITS.authors
    .flatMap((author) => [
      `  ${author.name}`,
      `  Role: ${author.role}`,
      `  Site: ${author.url}`,
      '',
    ])
    .join('\n');

  // `Last updated` záměrně vynecháno – build-time timestamp by lhal
  // (změna nemusela být v týmu/webu, jen deploy). Verze PHP vynechána
  // – nechceme udržovat číslo při každé aktualizaci. Hosting úmyslně
  // vynechán – nechceme útočníkům zjednodušit mapping stacku.
  const body = [
    '/* TEAM */',
    '',
    teamBlock,
    '/* SITE */',
    '',
    `  Site: ${SITE.url}`,
    `  Standards: HTML5, CSS3, WCAG 2.2 AA`,
    `  Components: Astro, Tailwind CSS, PHP`,
    '',
    '',
  ].join('\n');

  return new Response(body, {
    headers: { 'Content-Type': 'text/plain; charset=utf-8' },
  });
};
