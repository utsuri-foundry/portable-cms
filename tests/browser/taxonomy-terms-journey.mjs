import assert from "node:assert/strict";
import { connectLocalBrowser } from "./local-browser.mjs";

// A taxonomy field on Reference Studio: matches while typing, attach without a round trip, a new
// term in each language through the native form, and the note a term's own page gives a rename.
const origin = process.env.CMS_BROWSER_ORIGIN ?? "http://localhost:4183";
const debug = process.env.CMS_BROWSER_DEBUG_URL ?? "http://127.0.0.1:9224";
const browser = await connectLocalBrowser(origin, debug);
const { command, evaluate, ready, readyPage, navigate, browserErrors } = browser;
const project = "/records/project/10000000000000000000000000000001";
const research = "/records/discipline/80000000000000000000000000000002";
const key = async (name, code = name, keyCode = 0) => {
	await command("Input.dispatchKeyEvent", {
		type: "keyDown",
		key: name,
		code,
		windowsVirtualKeyCode: keyCode,
	});
	await command("Input.dispatchKeyEvent", {
		type: "keyUp",
		key: name,
		code,
		windowsVirtualKeyCode: keyCode,
	});
};
const type = async (selector, text) => {
	await evaluate(
		`(()=>{const input=document.querySelector(${JSON.stringify(selector)});input.focus();input.value='';input.dispatchEvent(new Event('input',{bubbles:true}));return true})()`,
	);
	await command("Input.insertText", { text });
};
const options = () =>
	evaluate(
		"[...document.querySelectorAll('#field-disciplines .admin-term-option')].map(o=>({text:o.firstElementChild.textContent,meta:o.querySelector('small')?.textContent??'',active:o.getAttribute('aria-selected')==='true',disabled:o.getAttribute('aria-disabled')==='true'}))",
	);
const chips = () =>
	evaluate(
		"[...document.querySelectorAll('#field-disciplines [data-term-selections] > li > span:first-child')].map(s=>s.textContent)",
	);
try {
	await command("Page.enable");
	await command("Runtime.enable");
	await command("Log.enable");
	await command("Page.navigate", { url: `${origin}/login` });
	await ready(
		"document.readyState === 'complete' && (document.querySelector('[name=login]') || document.querySelector('.admin-navigation'))",
	);
	if (await evaluate("document.querySelector('[name=login]') !== null")) {
		await evaluate(
			"document.querySelector('[name=login]').value='admin@portable.test';document.querySelector('[name=password]').value='portable-cms-local';document.querySelector('form').requestSubmit()",
		);
	}
	await ready(
		"location.pathname === '/' && document.querySelector('.admin-navigation')",
	);
	await navigate(project, "#field-disciplines");
	await ready(
		"document.querySelector('#query-disciplines')?.getAttribute('role') === 'combobox'",
	);
	const before = await chips();
	assert.equal(
		await evaluate("document.querySelector('#field-disciplines details')"),
		null,
		"the box is visible: no panel to open first",
	);

	// Typing lists matches, the exact name first, with usage; attached terms are marked, not offered.
	await type("#query-disciplines", "  RESEARCH ");
	await ready(
		"!document.querySelector('#field-disciplines .admin-term-options').hidden && document.querySelector('#query-disciplines').getAttribute('aria-expanded')==='true'",
		10000,
	);
	let listed = await options();
	assert.equal(
		listed[0].text,
		"Recerca",
		"the exact name leads, in the first language",
	);
	assert.match(listed[0].meta, /Research/, "with its other names");
	assert.match(
		listed[0].meta,
		/^Used by \d+ entr(y|ies)|^Not used yet/,
		"with its usage",
	);
	assert.equal(listed[0].active, true, "and is highlighted for Enter");
	assert.equal(
		listed.some((option) => /^Create/.test(option.text)),
		false,
		"an exact name offers no Create",
	);
	assert.equal(
		await evaluate(
			"document.querySelector('#query-disciplines').getAttribute('aria-activedescendant') === document.querySelector('#field-disciplines .admin-term-option[aria-selected=true]').id",
		),
		true,
		"the highlighted option is the combobox's active descendant",
	);
	await key("Enter", "Enter", 13);
	await ready(
		"[...document.querySelectorAll('#field-disciplines [data-term-selections] input[name=\"disciplines[]\"]')].some(i=>i.value==='80000000000000000000000000000002')",
		5000,
	);
	assert.equal(
		await evaluate("document.querySelector('#query-disciplines').value"),
		"",
		"the box empties for the next term",
	);
	assert.equal(
		await evaluate("document.activeElement?.id"),
		"query-disciplines",
		"focus stays in the box",
	);
	assert.match(
		await evaluate(
			"document.querySelector('#field-disciplines [role=status].admin-visually-hidden').textContent",
		),
		/Added “Recerca”/,
		"screen readers hear what was added",
	);
	await ready(
		"document.querySelector('[data-save-status]').textContent.includes('Saved')",
		20000,
	);
	await type("#query-disciplines", "research");
	await ready(
		"document.querySelectorAll('#field-disciplines .admin-term-option').length > 0",
		10000,
	);
	listed = await options();
	assert.equal(listed[0].disabled, true, "an attached term is marked");
	assert.match(listed[0].meta, /Selected/, "and says so");
	await key("Escape", "Escape", 27);
	assert.equal(
		await evaluate(
			"document.querySelector('#field-disciplines .admin-term-options').hidden",
		),
		true,
		"Escape closes the list",
	);

	// A new term: Create goes through the native form, which asks for the label in each language.
	await type("#query-disciplines", "Estudi del paisatge");
	await ready(
		"[...document.querySelectorAll('#field-disciplines .admin-term-option')].some(o=>o.textContent.startsWith('Create'))",
		10000,
	);
	listed = await options();
	assert.equal(
		listed.at(-1).text,
		"Create discipline “Estudi del paisatge”",
		"Create comes last",
	);
	await key("Enter", "Enter", 13);
	await readyPage("!!document.querySelector('[name=_term_disciplines__ca]')");
	assert.equal(
		await evaluate("document.querySelector('[name=_term_disciplines__ca]').value"),
		"Estudi del paisatge",
		"the typed text is the label in the first language",
	);
	await evaluate(
		"document.querySelector('[name=_term_disciplines__es]').value='Estudio del paisaje';document.querySelector('[name=_term_disciplines__en]').value='Landscape study';true",
	);
	await evaluate(
		"document.querySelector('[data-editorial-form]').requestSubmit(document.querySelector('button[value=\"term:disciplines\"]'))",
	);
	await readyPage(
		"!!document.querySelector('#field-disciplines .admin-picker__notice')",
	);
	assert.equal(
		await evaluate(
			"document.querySelector('#field-disciplines .admin-picker__notice').textContent",
		),
		"Created the discipline “Estudi del paisatge” and added it.",
		"the field says the new term was created and added",
	);
	assert.deepEqual(
		(await chips()).slice(0, before.length),
		before,
		"earlier terms stay",
	);
	assert.equal(
		(await chips()).length,
		before.length + 2,
		"Recerca and the new term are attached",
	);
	await ready(
		"document.querySelector('[data-save-status]').textContent.includes('Saved')",
		20000,
	);

	// The term's own page: usage, scope and what a new label does to its address in each language.
	await navigate(research, "[data-term-note]");
	const note = () =>
		evaluate(
			"[...document.querySelectorAll('[data-term-note] p')].map(p=>p.textContent)",
		);
	let lines = await note();
	assert.match(
		lines[0],
		/^Used by \d+ entr(y|ies)\. A new label changes this discipline/,
		"usage and scope",
	);
	assert.ok(
		lines.some(
			(line) => line === "English: Its page stays at /en/disciplines/research/.",
		),
		"each language says where the page is",
	);
	await evaluate("document.querySelector('[data-locale-tab=en]')?.click();true");
	await type('input[name="label__en"]', "Field research");
	await ready(
		"[...document.querySelectorAll('[data-term-note] p')].some(p=>p.textContent.includes('/en/disciplines/field-research/'))",
		10000,
	);
	lines = await note();
	assert.ok(
		lines.includes(
			"English: Its page moves from /en/disciplines/research/ to /en/disciplines/field-research/. The old address will lead to the new one.",
		),
		"a rename that moves the page says where to and that the old address redirects",
	);
	assert.ok(
		lines.includes("Català: Its page stays at /ca/disciplines/recerca/."),
		"languages whose label is unchanged keep their address",
	);
	assert.equal(
		await evaluate(
			"document.querySelector('[data-term-note]').getAttribute('aria-live')",
		),
		"polite",
		"the note is announced as it changes",
	);
	await type('input[name="label__en"]', "Research");
	await ready(
		"[...document.querySelectorAll('[data-term-note] p')].some(p=>p.textContent==='English: Its page stays at /en/disciplines/research/.')",
		10000,
	);
	await ready(
		"document.querySelector('[data-save-status]').textContent.includes('Saved')",
		20000,
	);

	// Phone width, both themes.
	for (const dark of [false, true]) {
		await command("Emulation.setDeviceMetricsOverride", {
			width: 360,
			height: 800,
			deviceScaleFactor: 1,
			mobile: false,
		});
		await command("Emulation.setEmulatedMedia", {
			features: [{ name: "prefers-color-scheme", value: dark ? "dark" : "light" }],
		});
		await navigate(project, "#field-disciplines");
		await type("#query-disciplines", "a");
		await ready(
			"!document.querySelector('#field-disciplines .admin-term-options').hidden",
			10000,
		);
		assert.equal(
			await evaluate("document.documentElement.scrollWidth <= window.innerWidth"),
			true,
			`the open list fits 360 pixels (${dark ? "dark" : "light"})`,
		);
		const contrast = await evaluate(
			"(()=>{const o=document.querySelector('#field-disciplines .admin-term-option');const s=getComputedStyle(o);return s.color!==getComputedStyle(o.closest('.admin-term-options')).backgroundColor})()",
		);
		assert.equal(contrast, true, "options are drawn in the theme's colours");
		await navigate(research, "[data-term-note]");
		assert.equal(
			await evaluate("document.documentElement.scrollWidth <= window.innerWidth"),
			true,
			"the note fits 360 pixels",
		);
	}
	await command("Emulation.clearDeviceMetricsOverride");
	await command("Emulation.setEmulatedMedia", { features: [] });
	assert.deepEqual(browserErrors, [], "no browser errors");
	process.stdout.write("Taxonomy terms journey passed.\n");
} finally {
	await browser.close();
}
