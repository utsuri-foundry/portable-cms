import assert from "node:assert/strict";
import { connectLocalBrowser } from "./local-browser.mjs";

// Status changes take one choice and one button; the list's row menu archives, brings back and deletes.
const origin = process.env.CMS_BROWSER_ORIGIN ?? "http://localhost:4183";
const debug = process.env.CMS_BROWSER_DEBUG_URL ?? "http://127.0.0.1:9224";
const browser = await connectLocalBrowser(origin, debug);
const { command, evaluate, ready, navigate, browserErrors } = browser;
const featured = "/records/project/10000000000000000000000000000001";

async function submit(expression, condition) {
	await evaluate("document.documentElement.setAttribute('data-browser-reloading', '')");
	await evaluate(expression);
	await ready(
		`!document.documentElement.hasAttribute('data-browser-reloading') && document.readyState==='complete' && (${condition})`,
	);
}

async function rowMenu(title) {
	// Keyboard: the summary takes focus and Enter opens the native disclosure.
	await evaluate(
		`[...document.querySelectorAll('[data-row-menu] > summary')].find(s=>s.getAttribute('aria-label').includes(${JSON.stringify(title)})).focus()`,
	);
	await command("Page.bringToFront");
	await command("Input.dispatchKeyEvent", {
		type: "keyDown",
		key: "Enter",
		code: "Enter",
		windowsVirtualKeyCode: 13,
		text: "\r",
	});
	await command("Input.dispatchKeyEvent", {
		type: "keyUp",
		key: "Enter",
		code: "Enter",
		windowsVirtualKeyCode: 13,
	});
	await ready("document.activeElement.parentElement.open === true");
	return evaluate(
		"[...document.activeElement.parentElement.querySelectorAll('.admin-table__actions button, .admin-table__actions a')].map(e=>e.textContent)",
	);
}

async function noHorizontalScroll(label) {
	assert.ok(
		await evaluate("document.documentElement.scrollWidth <= window.innerWidth"),
		`${label} fits 360 pixels`,
	);
}

try {
	await command("Page.enable");
	await command("Runtime.enable");
	await command("Log.enable");
	await command("Page.navigate", { url: `${origin}/login` });
	await ready(
		"document.readyState==='complete' && (document.querySelector('[name=login]') || document.querySelector('.admin-navigation'))",
	);
	if (await evaluate("!!document.querySelector('[name=login]')")) {
		await evaluate(
			"document.querySelector('[name=login]').value='admin@portable.test';document.querySelector('[name=password]').value='portable-cms-local';document.querySelector('form').requestSubmit()",
		);
	}
	await ready("location.pathname==='/' && document.querySelector('.admin-navigation')");
	await command("Emulation.setScriptExecutionDisabled", { value: true });

	// A new draft, made with the native form.
	await navigate("/records/project/new", "[data-editorial-form]");
	await submit(
		`(() => { const form=document.querySelector('[data-editorial-form]'); for (const locale of ['ca','es','en']) form.elements.namedItem('title__'+locale).value='Retired fictional film'; form.requestSubmit(); })()`,
		"location.pathname.match(/^\\/records\\/project\\/[a-f0-9]{32}$/)",
	);
	const path = await evaluate("location.pathname");
	const title = "Retired fictional film";

	// Change status: one choice, one button, no tick box.
	assert.equal(
		await evaluate(
			"document.querySelectorAll('[form=record-status-form][type=checkbox]').length",
		),
		0,
	);
	assert.equal(
		await evaluate(
			"document.querySelector('button[form=record-status-form]').textContent",
		),
		"Change",
	);
	await evaluate(
		"document.querySelector('.admin-rail-more:has([form=record-status-form]) > summary').click()",
	);
	await submit(
		"(() => { const select=document.querySelector('[form=record-status-form][name=_workflow_state]'); select.value='archived'; document.querySelector('button[form=record-status-form]').click(); })()",
		`location.pathname===${JSON.stringify(path)} && document.querySelector('[data-record-state]')?.textContent==='Archived'`,
	);
	assert.ok(
		await evaluate(
			`document.querySelector('a.admin-rail-action[href="${path}/delete"]')?.textContent==='Delete'`,
		),
		"an archived entry leads to its deletion from the record page too",
	);
	await submit(
		"(() => { document.querySelector('[form=record-status-form][name=_workflow_state]').value='draft'; document.querySelector('button[form=record-status-form]').click(); })()",
		`document.querySelector('[data-record-state]')?.textContent==='Draft'`,
	);

	// The list's row menu, by keyboard and without scripts.
	await navigate("/records/project", ".admin-table");
	assert.deepEqual(await rowMenu(title), ["Duplicate", "Archive"]);
	await submit(
		"[...document.activeElement.parentElement.querySelectorAll('button')].find(b=>b.textContent==='Archive').click()",
		"location.pathname==='/records/project' && document.querySelector('.admin-notice[role=status]')",
	);
	assert.equal(
		await evaluate("document.querySelector('.admin-notice[role=status]').textContent"),
		"Archived. To bring it back, choose Back to draft in its menu.",
	);
	assert.deepEqual(await rowMenu(title), ["Duplicate", "Back to draft", "Delete"]);
	await command("Emulation.setDeviceMetricsOverride", {
		width: 360,
		height: 800,
		deviceScaleFactor: 1,
		mobile: false,
	});
	await noHorizontalScroll("the list with an open row menu");
	assert.ok(
		await evaluate(
			"[...document.activeElement.parentElement.querySelectorAll('.admin-table__actions > *')].every(e=>{const r=e.getBoundingClientRect();return r.left>=0 && r.right<=window.innerWidth;})",
		),
		"every action of the open menu is on screen at 360 pixels",
	);
	await submit(
		"[...document.activeElement.parentElement.querySelectorAll('a')].find(a=>a.textContent==='Delete').click()",
		"location.pathname.endsWith('/delete') && document.querySelector('form[action$=\"/delete\"] button')",
	);

	// The one confirmation.
	assert.equal(
		await evaluate("document.querySelector('h1').textContent"),
		`Delete “${title}”?`,
	);
	assert.match(
		await evaluate("document.querySelector('main').textContent"),
		/deleted for good/,
	);
	assert.equal(
		await evaluate("document.querySelectorAll('main input[type=checkbox]').length"),
		0,
	);
	await noHorizontalScroll("the deletion confirmation");
	await submit(
		"document.querySelector('form[action$=\"/delete\"] button').click()",
		"location.pathname==='/records/project' && document.querySelector('.admin-notice[role=status]')",
	);
	assert.equal(
		await evaluate("document.querySelector('.admin-notice[role=status]').textContent"),
		"Deleted.",
	);
	assert.equal(
		await evaluate(
			`[...document.querySelectorAll('.admin-table__title')].some(a=>a.textContent===${JSON.stringify(title)})`,
		),
		false,
	);
	await command("Emulation.clearDeviceMetricsOverride");

	// An entry another page lists names that page instead of offering Delete.
	await navigate(featured, "[data-record-state]");
	const featuredTitle = await evaluate("document.querySelector('h1').textContent");
	const wasReady =
		(await evaluate("document.querySelector('[data-record-state]').textContent")) !==
		"Draft";
	await navigate("/records/project", ".admin-table");
	await rowMenu(featuredTitle);
	await submit(
		"[...document.activeElement.parentElement.querySelectorAll('button')].find(b=>b.textContent==='Archive').click()",
		"document.querySelector('.admin-notice[role=status]')",
	);
	await navigate(`${featured}/delete`, "h1");
	assert.match(
		await evaluate("document.querySelector('[role=alert]').textContent"),
		/These pages point to this entry/,
	);
	assert.ok(
		await evaluate(
			"document.querySelectorAll('main .admin-list a[href^=\"/records/\"]').length > 0",
		),
		"the pointing pages are links",
	);
	assert.equal(
		await evaluate("document.querySelectorAll('form[action$=\"/delete\"]').length"),
		0,
	);
	// Put the fixture back as it was: draft, then ready again.
	await navigate(featured, "#record-status-form");
	await submit(
		"(() => { document.querySelector('[form=record-status-form][name=_workflow_state]').value='draft'; document.querySelector('button[form=record-status-form]').click(); })()",
		`document.querySelector('[data-record-state]')?.textContent==='Draft'`,
	);
	if (wasReady) {
		await submit(
			"document.querySelector('[form=record-publish-form]').click()",
			`document.querySelector('[data-record-state]')?.textContent!=='Draft'`,
		);
	}
	assert.deepEqual(browserErrors, []);
	process.stdout.write(
		"PASS record actions: one-choice status change, keyboard row menu archive, back to draft and delete without scripts, one confirmation, references named with links, 360 pixels.\n",
	);
} finally {
	await browser.close();
}
