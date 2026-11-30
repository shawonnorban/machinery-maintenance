// Renders flow.html to a two-page PDF and one PNG per page (2× for sharp mail images).
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { createRequire } from 'node:module';
const require = createRequire('C:/wamp64/www/machinery-maintenance/frontend/package.json');
const { chromium } = require('@playwright/test');

const here = path.dirname(fileURLToPath(import.meta.url));
const out = process.argv[2];
const browser = await chromium.launch();
const page = await (await browser.newContext({ viewport: { width: 1123, height: 794 }, deviceScaleFactor: 2 })).newPage();
await page.goto(pathToFileURL(path.join(here, 'flow.html')).href);
await page.pdf({ path: path.join(out, 'Merchandising-Work-Flow.pdf'), width: '297mm', height: '210mm', printBackground: true });
const pages = await page.locator('.page').all();
const names = ['Order-Summary-Work-Flow.png', 'Pre-Budget-Work-Flow.png'];
for (let i = 0; i < pages.length; i++) await pages[i].screenshot({ path: path.join(out, names[i]) });
await browser.close();
console.log('done');
