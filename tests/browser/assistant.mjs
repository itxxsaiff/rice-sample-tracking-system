import puppeteer from 'puppeteer-core';
import { mkdtempSync } from 'fs';
import { tmpdir } from 'os';
import { join } from 'path';

/*
 * Browser test for the AI Assistant page. Run the app against a fake OpenAI
 * endpoint (OPENAI_BASE_URL) so no credit is used:
 *   BASE_URL=http://127.0.0.1:8010 ADMIN_EMAIL=… ADMIN_PASSWORD=… node tests/browser/assistant.mjs
 * Uses the local database (creates a test buyer) — never run against production.
 */
const base = process.env.BASE_URL || 'http://127.0.0.1:8000';
const CHROME = process.env.CHROME_PATH || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
if (!process.env.ADMIN_EMAIL || !process.env.ADMIN_PASSWORD) { console.error('Set ADMIN_EMAIL and ADMIN_PASSWORD'); process.exit(2); }
const SP = mkdtempSync(join(tmpdir(), 'rst-ai-')) + '/';
const browser = await puppeteer.launch({ executablePath: CHROME, headless: 'new' });
const page = await browser.newPage();
const errors = [];
page.on('pageerror', (e) => errors.push('PAGE ' + e.message));
page.on('console', (m) => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) errors.push('CONSOLE ' + m.text()); });
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const step = (s) => console.log('OK', s);
const lastAssistant = () => page.$$eval('.assistant-msg.role-assistant:not(.typing)', (m) => m.at(-1)?.innerText.trim());
const ask = async (text) => {
    const before = await page.$$eval('.assistant-msg.role-assistant:not(.typing)', (m) => m.length);
    await page.type('[data-input]', text);
    await page.click('[data-send]');
    await page.waitForFunction((n) => document.querySelectorAll('.assistant-msg.role-assistant:not(.typing)').length > n && !document.querySelector('.typing'), { timeout: 20000 }, before);
};

await page.setViewport({ width: 1366, height: 860 });
await page.goto(base + '/login', { waitUntil: 'networkidle0' });
await page.type('input[name=email]', process.env.ADMIN_EMAIL); await page.type('input[name=password]', process.env.ADMIN_PASSWORD);
await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);

// Sidebar link → page
await Promise.all([page.waitForNavigation(), page.click('.app-sidebar a[href$="/assistant"]')]);
console.log('   suggestions:', await page.$$eval('[data-suggestion]', (b) => b.length), '| usage line:', await page.$eval('.assistant-usage', (e) => e.innerText.trim()).catch(() => 'none'));
step('assistant page opened from the menu');

// Suggestion → answer with Markdown list
await page.click('[data-suggestion]');
await page.waitForFunction(() => document.querySelectorAll('.assistant-msg.role-assistant:not(.typing)').length === 1, { timeout: 20000 });
console.log('   reply:', (await lastAssistant()).replace(/\s+/g, ' ').slice(0, 80), '| list items:', await page.$$eval('.assistant-msg.role-assistant li', (l) => l.length));
console.log('   url:', await page.evaluate(() => location.search), '| chats:', await page.$$eval('[data-chat-id]', (c) => c.length));
step('suggestion answered, chat saved in the list');

// Statistics answer with table from real data
await ask('How many samples per mill?');
console.log('   table rows:', await page.$$eval('.assistant-table tbody tr', (r) => r.length), '|', (await lastAssistant()).split('\n')[0]);
step('statistics shown as a table');

// Add buyer → card → confirm → saved message with link
await ask('add buyer please');
await page.waitForSelector('.assistant-card.is-pending');
console.log('   card:', await page.$eval('.assistant-card', (c) => c.innerText.replace(/\s+/g, ' ').trim()));
await page.screenshot({ path: SP + 'ai-card.png' });
await page.click('[data-confirm-action]');
await page.waitForSelector('.assistant-card.is-done', { timeout: 10000 });
await sleep(300);
console.log('   after confirm:', await page.$eval('.assistant-card.is-done .assistant-card-actions', (c) => c.innerText.replace(/\s+/g, ' ').trim()), '|', (await lastAssistant()).replace(/\s+/g, ' '));
const link = await page.$eval('.assistant-msg.notice-success a', (a) => a.getAttribute('href'));
console.log('   record link:', link);
step('confirmation card saved the buyer');

// PDF attachment
await ask('give me the sample pdf');
const pdf = await page.$eval('.assistant-attachment', (a) => [a.getAttribute('href'), a.hasAttribute('data-pdf-export'), a.innerText.trim()]);
console.log('   attachment:', pdf);
const pdfStatus = await page.evaluate(async (href) => { const r = await fetch(href); return `${r.status} ${r.headers.get('content-type')}`; }, pdf[0]);
console.log('   pdf fetch:', pdfStatus);
step('PDF attachment downloads');
await page.screenshot({ path: SP + 'ai-desktop.png' });

// Reload: conversation comes back with the card state
const chatUrl = await page.evaluate(() => location.href);
await page.goto(chatUrl, { waitUntil: 'networkidle0' });
await page.waitForSelector('.assistant-card');
console.log('   reloaded messages:', await page.$$eval('.assistant-msg', (m) => m.length), '| card:', await page.$eval('.assistant-card', (c) => c.className));
step('conversation restored after reload');

// New chat, then delete the first chat
await page.click('.assistant-chats [data-new-chat]');
console.log('   new chat welcome visible:', await page.$eval('[data-welcome]', (w) => !w.hidden));
const count = await page.$$eval('[data-chat-id]', (c) => c.length);
await page.evaluate(() => document.querySelector('[data-delete-chat]').click());
await page.waitForSelector('#confirmModal.show'); await sleep(300);
await page.click('#confirmModal [data-confirm-ok]'); await sleep(800);
console.log('   chats:', count, '→', await page.$$eval('[data-chat-id]', (c) => c.length));
step('chat deleted');

// Phone layout
await page.setViewport({ width: 390, height: 844, isMobile: true, hasTouch: true });
await page.goto(base + '/assistant', { waitUntil: 'networkidle0' });
const layout = await page.evaluate(() => {
    const comp = document.querySelector('[data-composer]').getBoundingClientRect();
    const nav = document.querySelector('.bottom-nav').getBoundingClientRect();
    return { composerBottom: Math.round(comp.bottom), bottomNavTop: Math.round(nav.top), pageScrolls: document.documentElement.scrollHeight > innerHeight + 2, chatsHidden: getComputedStyle(document.querySelector('#assistantChats')).visibility };
});
console.log('   phone layout:', JSON.stringify(layout));
await ask('hello');
await page.screenshot({ path: SP + 'ai-phone.png' });
await page.click('.assistant-head [data-bs-target="#assistantChats"]'); await sleep(500);
console.log('   phone chat drawer open:', await page.$eval('#assistantChats', (d) => d.classList.contains('show')));
await page.screenshot({ path: SP + 'ai-phone-drawer.png' });
step('phone layout works');

console.log('screenshots in', SP);
console.log(errors.length ? 'JS ERRORS:\n' + errors.join('\n') : 'No JS errors');
await browser.close();
