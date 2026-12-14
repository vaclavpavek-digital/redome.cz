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
  const lastUpdated = new Date().toISOString().slice(0, 10); // YYYY-MM-DD

  const teamBlock = CREDITS.authors
    .flatMap((author) => [
      `  ${author.name}`,
      `  Role: ${author.role}`,
      `  Site: ${author.url}`,
      '',
    ])
    .join('\n');

  const body = [
    '/* TEAM */',
    '',
    teamBlock,
    '/* SITE */',
    '',
    `  Last updated: ${lastUpdated}`,
    `  Site: ${SITE.url}`,
    `  Standards: HTML5, CSS3, WCAG 2.2 AA`,
    `  Components: Astro 5, Tailwind CSS, PHP 8.5 (kontaktní formulář)`,
    `  Hosting: Wedos (Apache + FTPS atomic swap deploy)`,
    '',
    '',
  ].join('\n');

  return new Response(body, {
    headers: { 'Content-Type': 'text/plain; charset=utf-8' },
  });
};
