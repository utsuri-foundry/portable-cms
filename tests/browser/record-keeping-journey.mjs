import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { connectLocalBrowser } from "./local-browser.mjs";

const origin = process.env.CMS_BROWSER_ORIGIN;
const debug = process.env.CMS_BROWSER_DEBUG_URL;
assert.ok(origin && debug && process.env.CMS_BROWSER_WORKER_CONFIG);
const browser = await connectLocalBrowser(origin, debug);
const other = await connectLocalBrowser(origin, debug);
const record = "/records/article/30000000000000000000000000000001";
const { command, evaluate, ready, navigate } = browser;
async function login(tab) {
	await tab.navigate("/login", "main");
	if (await tab.evaluate("!!document.querySelector('[name=login]')")) {
		await tab.evaluate(
			"document.querySelector('[name=login]').value='admin@portable.test';document.querySelector('[name=password]').value='portable-cms-local';document.querySelector('form').requestSubmit()",
		);
		await tab.ready(
			"location.pathname==='/' && document.querySelector('.admin-navigation')",
		);
	}
}
async function type(tab, name, value) {
	await tab.evaluate(
		`(() => { const input=document.querySelector('[name="${name}"]');input.value=${JSON.stringify(value)};input.dispatchEvent(new Event('input',{bubbles:true})); })()`,
	);
}
async function saved(tab, previous) {
	await tab.ready(
		`document.querySelector('[name=_edit_sequence]')?.value !== ${JSON.stringify(previous)} && document.querySelector('[data-save-status]')?.textContent.startsWith('Saved at ')`,
	);
}
try {
	for (const tab of [browser, other]) {
		await tab.command("Page.enable");
		await tab.command("Runtime.enable");
		await tab.command("Network.enable");
	}
	await command("Emulation.setDeviceMetricsOverride", {
		width: 1440,
		height: 900,
		deviceScaleFactor: 1,
		mobile: false,
	});
	await login(browser);
	await navigate(record, '[data-keeping="true"]');
	assert.deepEqual(
		await evaluate(
			"(() => { const star = document.querySelector('label .admin-field__required, legend .admin-field__required'); return [star?.textContent, document.querySelector('.admin-form__required')?.textContent, !!star?.closest('label, legend'), document.querySelectorAll('[required]').length > 0, document.querySelector('.admin-field__hint') === null]; })()",
		),
		["*Required", "* required fields", true, true, true],
		"required fields carry a star, one legend explains it, the state stays exposed and nothing explanatory is visible by default",
	);
	assert.equal(
		await evaluate(
			"document.querySelector('.admin-editor__main .admin-form__required') === null && document.querySelector('.admin-form .admin-editor ~ .admin-form__required') !== null",
		),
		true,
		"the star legend is a footnote under the editor, not its first line",
	);
	assert.deepEqual(
		await evaluate(
			`(() => {
				const toggle = document.querySelector('[data-help-toggle]');
				const details = toggle.closest('details');
				if (details) details.open = true;
				const text = document.getElementById(toggle.getAttribute('aria-controls'));
				const field = document.querySelector('[name=title__en]');
				const before = field.getBoundingClientRect().top;
				toggle.click();
				const rect = text.getBoundingClientRect();
				const anchor = toggle.getBoundingClientRect();
				return [text.getAttribute('popover'), text.matches(':popover-open'), text.checkVisibility(), field.getBoundingClientRect().top === before, rect.top > anchor.bottom && rect.left >= 16 && rect.right <= innerWidth - 16];
			})()`,
		),
		["auto", true, true, true, true],
		"an explanation opens over the page under its control, inside the gutters, without moving the form",
	);
	for (const type of ["keyDown", "keyUp"])
		await command("Input.dispatchKeyEvent", {
			type,
			key: "Escape",
			code: "Escape",
			windowsVirtualKeyCode: 27,
		});
	await ready(
		"(() => { const toggle = document.querySelector('[data-help-toggle]'); const text = document.getElementById(toggle.getAttribute('aria-controls')); return !text.matches(':popover-open') && toggle.getAttribute('aria-expanded') === 'false' && !text.hasAttribute('data-open'); })()",
	);
	assert.equal(
		await evaluate("document.querySelector('[data-record-save]').hidden"),
		true,
		"scripted editor has no visible Save button",
	);
	assert.equal(
		await evaluate("document.querySelector('[data-record-save]').checkVisibility()"),
		false,
	);
	let sequence = await evaluate(
		"document.querySelector('[name=_edit_sequence]').value",
	);
	await type(browser, "title__en", "Kept automatically in the browser");
	await saved(browser, sequence);
	const revision = await evaluate("document.querySelector('[name=_revision]').value");
	sequence = await evaluate("document.querySelector('[name=_edit_sequence]').value");
	await type(
		browser,
		"excerpt__en",
		"The next edit belongs to the same editing revision.",
	);
	await saved(browser, sequence);
	assert.equal(
		await evaluate("document.querySelector('[name=_revision]').value"),
		revision,
		"consecutive changes are one revision",
	);
	await navigate(record, '[data-keeping="true"]');
	assert.equal(
		await evaluate("document.querySelector('[name=title__en]').value"),
		"Kept automatically in the browser",
		"reload reads kept content",
	);
	const maximum = await evaluate(
		"document.querySelector('[name=title__en]').maxLength",
	);
	await type(browser, "title__en", "x".repeat(maximum + 1));
	await type(browser, "excerpt__en", "Valid text survives an invalid sibling field.");
	await ready(
		"document.querySelector('[data-save-status]').textContent.startsWith('Not saved:') && document.querySelector('[data-keep-error]')",
	);
	assert.equal(
		await evaluate("document.querySelector('[name=title__en]').value.length"),
		maximum + 1,
		"invalid text stays in the page",
	);
	await other.navigate(record, '[data-keeping="true"]');
	assert.equal(
		await other.evaluate("document.querySelector('[name=excerpt__en]').value"),
		"Valid text survives an invalid sibling field.",
		"valid fields still reach MariaDB",
	);
	sequence = await evaluate("document.querySelector('[name=_edit_sequence]').value");
	await type(browser, "title__en", "Corrected title");
	await saved(browser, sequence);
	assert.equal(
		await evaluate("document.querySelectorAll('[data-keep-error]').length"),
		0,
	);
	await command("Network.emulateNetworkConditions", {
		offline: true,
		latency: 0,
		downloadThroughput: -1,
		uploadThroughput: -1,
	});
	await type(browser, "title__en", "Typed while offline");
	await ready(
		"document.querySelector('[data-save-status]').textContent.startsWith('Not saved:')",
	);
	await evaluate("document.querySelector('[name=title__en]').focus()");
	for (const type of ["keyDown", "keyUp"])
		await command("Input.dispatchKeyEvent", {
			type,
			key: "Enter",
			code: "Enter",
			windowsVirtualKeyCode: 13,
		});
	assert.equal(
		await evaluate("location.pathname"),
		record,
		"Enter keeps edits in the page during a network failure",
	);
	assert.equal(
		await evaluate("document.querySelector('[name=title__en]').value"),
		"Typed while offline",
	);
	sequence = await evaluate("document.querySelector('[name=_edit_sequence]').value");
	await command("Network.emulateNetworkConditions", {
		offline: false,
		latency: 0,
		downloadThroughput: -1,
		uploadThroughput: -1,
	});
	await evaluate("window.dispatchEvent(new Event('online'))");
	await saved(browser, sequence);
	assert.equal(
		await evaluate("document.querySelector('[data-keep-retry]').hidden"),
		true,
	);
	execFileSync(
		"php",
		[
			"tests/php/expire-record-editing-session.php",
			process.env.CMS_BROWSER_WORKER_CONFIG,
		],
		{ timeout: 15000 },
	);
	await type(browser, "title__en", "Kept after signing in again");
	await ready(
		"document.querySelector('[data-save-status]').textContent.includes('Sign in again')",
	);
	await login(other);
	sequence = await evaluate("document.querySelector('[name=_edit_sequence]').value");
	await evaluate("window.dispatchEvent(new Event('focus'))");
	await saved(browser, sequence);
	assert.equal(
		await evaluate("document.querySelector('[name=title__en]').value"),
		"Kept after signing in again",
		"re-authentication needs no retyping",
	);
	await other.navigate(record, '[data-keeping="true"]');
	sequence = await evaluate("document.querySelector('[name=_edit_sequence]').value");
	await type(browser, "title__en", "First tab wins");
	await saved(browser, sequence);
	await type(other, "title__en", "Second tab preserves its own words");
	await other.ready(
		"document.querySelector('[data-conflict-summary]') && document.readyState==='complete'",
	);
	assert.equal(
		await other.evaluate("document.querySelector('[name=title__en]').value"),
		"Second tab preserves its own words",
	);
	assert.equal(
		await other.evaluate(
			"document.querySelector('[data-editorial-form]').dataset.keeping",
		),
		undefined,
		"automatic writes stop at a conflict",
	);
	await other.evaluate(
		"document.querySelector('[data-editorial-form]').dataset.conflictRetry='true';document.querySelector('[data-editorial-form]').requestSubmit(document.querySelector('[name=_editor_action][value^=\"search:\"]'))",
	);
	await other.ready(
		"document.querySelector('[data-conflict-summary]') && !document.querySelector('[data-conflict-retry]') && document.readyState==='complete'",
	);
	assert.equal(
		await other.evaluate("document.querySelector('[name=title__en]').value"),
		"Second tab preserves its own words",
		"picker actions retain the same-revision conflict and input",
	);
	await navigate(record, '[data-keeping="true"]');
	assert.equal(
		await evaluate("document.querySelector('[name=title__en]').value"),
		"First tab wins",
	);
	// A new record: the first keep creates it, and one editor in one tab goes on typing at once.
	// Were the page replaced by the record's own after that keep, the words typed meanwhile would
	// be kept by the leaving page only after the new one was drawn, with an older edit sequence,
	// and its next keep would be refused as a conflict although nobody else wrote. The page types
	// them itself the moment the record is saved; the mark on the first document tells documents
	// apart.
	const creator = await connectLocalBrowser(origin, debug);
	try {
		await creator.command("Page.enable");
		await creator.command("Runtime.enable");
		await creator.command("Emulation.setDeviceMetricsOverride", {
			width: 1440,
			height: 900,
			deviceScaleFactor: 1,
			mobile: false,
		});
		await creator.navigate("/records/article/new", '[data-keeping="true"]');
		await creator.evaluate("document.querySelector('[data-live-toggle]').click()");
		await creator.ready("!document.querySelector('[data-live-preview]').hidden");
		await creator.evaluate(`(() => {
			document.documentElement.setAttribute('data-first-document', '');
			document.querySelector('[data-editorial-form]').addEventListener('record-saved', () => setTimeout(() => {
				const input = document.querySelector('[name=excerpt__en]');
				input.value = 'Typed as soon as the record was created.';
				input.dispatchEvent(new Event('input', { bubbles: true }));
			}), { once: true });
		})()`);
		await type(creator, "title__en", "A newly kept draft");
		await creator.ready(
			"document.readyState==='complete' && /^\\/records\\/article\\/[a-f0-9]{32}$/.test(location.pathname) && document.querySelector('[data-keeping=true]') && document.querySelector('[data-save-status]').textContent.startsWith('Saved at ') && (!document.documentElement.hasAttribute('data-first-document') || document.querySelector('[name=excerpt__en]').value !== '')",
		);
		const created = await creator.evaluate("location.pathname");
		const second = await creator.evaluate(
			"document.querySelector('[name=_edit_sequence]').value",
		);
		await type(creator, "excerpt__en", "And the editor goes on typing.");
		await creator.ready(
			`!!document.querySelector('[data-conflict-summary]') || (document.querySelector('[name=_edit_sequence]')?.value !== ${JSON.stringify(second)} && document.querySelector('[data-save-status]')?.textContent.startsWith('Saved at '))`,
		);
		assert.equal(
			await creator.evaluate("!!document.querySelector('[data-conflict-summary]')"),
			false,
			"one editor in one tab never meets a conflict while creating a record",
		);
		assert.deepEqual(
			await creator.evaluate(
				"[document.documentElement.hasAttribute('data-first-document'), location.pathname]",
			),
			[true, created],
			"the first keep gives the page the record's address without replacing it",
		);
		// The page is the record's own: its heading, actions and previews name the record.
		assert.deepEqual(
			await creator.evaluate(`(() => {
				const path = (node, name) => new URL(node.getAttribute(name), location.href).pathname;
				const state = document.querySelector('[data-record-state]');
				return {
					heading: document.querySelector('h1').textContent,
					title: document.title,
					crumb: document.querySelector('.admin-breadcrumbs [aria-current=page]').textContent,
					meta: [...document.querySelectorAll('.admin-page-header .admin-status')].find((node) => node.checkVisibility())?.textContent,
					// Beside the open live preview the narrow rail folds the state away, as on any record.
					state: state && !state.closest('[hidden]') ? state.textContent : null,
					ready: document.querySelector('button[form=record-publish-form]')?.checkVisibility(),
					status: path(document.getElementById('record-status-form'), 'action'),
					duplicate: path(document.getElementById('record-duplicate-form'), 'action'),
					exact: path(document.getElementById('record-exact-preview-form'), 'action'),
					live: document.querySelector('[data-live-preview]').dataset.endpoint,
					open: !document.querySelector('[data-live-preview]').hidden,
					uploads: [...document.querySelectorAll('[data-media-upload]')].every((panel) => panel.dataset.recordId === location.pathname.split('/')[3]),
					sequences: new Set([...document.querySelectorAll('[name=_edit_sequence]')].map((input) => input.value)).size,
				};
			})()`),
			{
				heading: "A newly kept draft",
				title: "A newly kept draft",
				crumb: "A newly kept draft",
				meta: "Draft",
				state: "Draft",
				ready: true,
				status: `${created}/status`,
				duplicate: `${created}/duplicate`,
				exact: `${created}/exact-preview`,
				live: `${created}/live-preview`,
				open: true,
				uploads: true,
				sequences: 1,
			},
			"the page is the record's own",
		);
		await other.navigate(created, '[data-keeping="true"]');
		assert.deepEqual(
			await other.evaluate(
				"[document.querySelector('[name=title__en]').value, document.querySelector('[name=excerpt__en]').value]",
			),
			["A newly kept draft", "And the editor goes on typing."],
			"every keep reached MariaDB",
		);
		// The live preview stays open across a reload of the record's page.
		await creator.reload();
		await creator.ready(
			"document.querySelector('[data-keeping=true]') && !document.querySelector('[data-live-preview]').hidden",
		);
		// A rail action works at once, with the sequence of the latest keep.
		await creator.evaluate(
			"document.querySelector('.admin-rail-more:has([form=record-status-form]) > summary').click()",
		);
		await creator.evaluate(
			"document.documentElement.setAttribute('data-first-document', '')",
		);
		await creator.evaluate(
			"(() => { const select=document.querySelector('[form=record-status-form][name=_workflow_state]'); select.value='archived'; document.querySelector('button[form=record-status-form]').click(); })()",
		);
		await creator.ready(
			`!document.documentElement.hasAttribute('data-first-document') && document.readyState==='complete' && location.pathname===${JSON.stringify(created)} && document.querySelector('[data-record-state]')?.textContent==='Archived'`,
		);
	} finally {
		await creator.close();
	}
	await command("Emulation.setDeviceMetricsOverride", {
		width: 360,
		height: 780,
		deviceScaleFactor: 1,
		mobile: false,
	});
	await navigate("/records/article/new", '[data-keeping="true"]');
	await evaluate("document.documentElement.setAttribute('data-first-document', '')");
	await type(browser, "title__en", "A second newly kept draft");
	await ready(
		"/^\\/records\\/article\\/[a-f0-9]{32}$/.test(location.pathname) && document.querySelector('[data-save-status]')?.textContent.startsWith('Saved at ')",
	);
	assert.deepEqual(
		await evaluate(
			"[document.documentElement.hasAttribute('data-first-document'), document.querySelector('[name=title__en]').value]",
		),
		[true, "A second newly kept draft"],
		"a new draft keeps itself in place",
	);
	assert.equal(
		await evaluate("document.documentElement.scrollWidth <= innerWidth"),
		true,
		"automatic save bar fits at 360px",
	);
	await command("Emulation.setScriptExecutionDisabled", { value: true });
	await navigate(record, "[data-record-save]");
	assert.equal(
		await evaluate("document.querySelector('[data-record-save]').hidden"),
		false,
		"native Save remains available without scripts",
	);
	await type(browser, "title__en", "Explicit native save still works");
	await evaluate(
		"document.querySelector('[data-editorial-form]').requestSubmit(document.querySelector('[data-record-save]'))",
	);
	await ready(
		"document.readyState==='complete' && document.querySelector('[data-save-status]').textContent.startsWith('Saved ')",
	);
	await navigate(record, "[data-editorial-form]");
	assert.equal(
		await evaluate("document.querySelector('[name=title__en]').value"),
		"Explicit native save still works",
	);
	process.stdout.write(
		"PASS automatic record keeping browser: debounce/reload, one editing revision, partial validation, offline retry, expired session and other-tab sign-in, stale-tab conflict with retained input, new drafts kept in place without a concurrent-host conflict, phone layout and native no-script save.\n",
	);
} finally {
	await command("Network.emulateNetworkConditions", {
		offline: false,
		latency: 0,
		downloadThroughput: -1,
		uploadThroughput: -1,
	});
	await command("Emulation.setScriptExecutionDisabled", { value: false });
	await browser.close();
	await other.close();
}
