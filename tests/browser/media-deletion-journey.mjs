import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { resolve } from "node:path";
import { connectLocalBrowser } from "./local-browser.mjs";

// Files nothing uses are deleted from their page or by selection, after one confirmation; used files say where.
const origin = process.env.CMS_BROWSER_ORIGIN ?? "http://localhost:4183";
const debug = process.env.CMS_BROWSER_DEBUG_URL ?? "http://127.0.0.1:9224";
const browser = await connectLocalBrowser(origin, debug);
const { command, evaluate, ready, navigate, setFiles, browserErrors } = browser;
const used = "d0000000000000000000000000000001";
const files = [
	"d0000000000000000000000000000002",
	"d0000000000000000000000000000003",
].map((id) =>
	resolve(`profiles/reference-studio/fixtures/media/${id}-display_1600_webp.webp`),
);

async function submit(expression, condition) {
	await evaluate("document.documentElement.setAttribute('data-browser-reloading', '')");
	await evaluate(expression);
	await ready(
		`!document.documentElement.hasAttribute('data-browser-reloading') && document.readyState==='complete' && (${condition})`,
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

	// Two new website images, prepared by the scheduled worker.
	await navigate("/media", "#media-files");
	const before = await evaluate(
		"[...document.querySelectorAll('.admin-media-card > a')].map(a=>a.pathname)",
	);
	await setFiles("#media-files", files);
	await submit(
		"(() => { document.querySelector('#media-owner').value='website'; document.querySelector('.admin-upload').requestSubmit(); })()",
		"location.pathname!=='/media' || document.querySelector('[role=alert]')",
	);
	execFileSync(
		"php",
		[
			"tools/conventional-media-worker.php",
			`--config=${process.env.CMS_BROWSER_WORKER_CONFIG}`,
			"--max-jobs=10",
			"--max-seconds=40",
		],
		{ timeout: 50000 },
	);
	await navigate("/media", ".admin-media-grid");
	const added = (
		await evaluate(
			"[...document.querySelectorAll('.admin-media-card > a')].map(a=>a.pathname)",
		)
	).filter((path) => !before.includes(path));
	assert.equal(added.length, 2, "both uploads are in the library");

	// A file nothing uses: Delete is a quiet disclosure that is itself the confirmation.
	await navigate(added[0], ".admin-media-usage");
	assert.match(
		await evaluate("document.querySelector('.admin-media-usage').textContent"),
		/No page uses this file yet\./,
	);
	assert.equal(
		await evaluate(
			"document.querySelector('.admin-media-delete > summary').textContent",
		),
		"Delete file",
	);
	await evaluate("document.querySelector('.admin-media-delete > summary').click()");
	await submit(
		"document.querySelector('button[form=media-delete-form]').click()",
		"location.pathname==='/media' && document.querySelector('.admin-notice[role=status]')",
	);
	assert.equal(
		await evaluate("document.querySelector('.admin-notice[role=status]').textContent"),
		"1 file deleted.",
	);
	assert.equal(
		await evaluate(`fetch(${JSON.stringify(added[0])}).then(r=>r.status)`),
		404,
	);

	// A used file says where, with links, and offers no Delete.
	await navigate(`/media/${used}`, ".admin-media-usage");
	assert.ok(
		await evaluate(
			"document.querySelectorAll('.admin-media-usage .admin-list a[href^=\"/records/\"]').length > 0",
		),
		"uses are links",
	);
	assert.match(
		await evaluate("document.querySelector('.admin-media-usage').textContent"),
		/To delete it, first remove it from these pages\./,
	);
	assert.equal(
		await evaluate(
			"document.querySelectorAll('.admin-media-delete, #media-delete-form button').length",
		),
		0,
	);

	// Several at once: a review says what goes and what stays, then one button.
	await navigate("/media", ".admin-media-grid");
	// The first page holds the new file; pick a file on it that a page uses (earlier journeys add many).
	const onPage = await evaluate(
		`(async () => { for (const box of document.querySelectorAll('[name="media_ids[]"]')) { const html = await fetch('/media/' + box.value).then((r) => r.text()); if (new DOMParser().parseFromString(html, 'text/html').querySelector('.admin-media-usage .admin-list a')) return box.value; } return null; })()`,
	);
	assert.ok(onPage, "the first library page has a used file");
	await submit(
		`(() => { for (const id of ${JSON.stringify([added[1].split("/").pop(), onPage])}) document.querySelector('[name="media_ids[]"][value="'+id+'"]').checked=true; document.querySelector('button[formaction="/media/delete"]').click(); })()`,
		"location.pathname==='/media/delete' && document.querySelector('h1')",
	);
	assert.equal(
		await evaluate("document.querySelector('h1').textContent"),
		"Delete files",
	);
	assert.match(
		await evaluate("document.querySelector('main').textContent"),
		/This file is deleted for good\./,
	);
	assert.match(
		await evaluate("document.querySelector('main').textContent"),
		/1 file stays/,
	);
	assert.ok(
		await evaluate(
			"document.querySelectorAll('.admin-media-delete__uses a[href]').length > 0",
		),
		"the file that stays names its pages or Website settings, as links",
	);
	await command("Emulation.setDeviceMetricsOverride", {
		width: 360,
		height: 800,
		deviceScaleFactor: 1,
		mobile: false,
	});
	assert.ok(
		await evaluate("document.documentElement.scrollWidth <= window.innerWidth"),
		"the review fits 360 pixels",
	);
	await command("Emulation.clearDeviceMetricsOverride");
	assert.equal(
		await evaluate(
			"document.querySelectorAll('main form [name=\"media_ids[]\"]').length",
		),
		1,
		"only the unused file is sent",
	);
	await submit(
		"document.querySelector('main form button.admin-button--danger').click()",
		"location.pathname==='/media' && document.querySelector('.admin-notice[role=status]')",
	);
	assert.equal(
		await evaluate("document.querySelector('.admin-notice[role=status]').textContent"),
		"1 file deleted.",
	);
	assert.equal(
		await evaluate(`fetch('/media/${onPage}').then(r=>r.status)`),
		200,
		"the used file is still there",
	);
	// The deleted page answering 404 is the check above, not a page error.
	assert.deepEqual(
		browserErrors.filter((error) => !error.endsWith(added[0])),
		[],
	);
	process.stdout.write(
		"PASS media deletion: unused file deleted from its page and by selection after one confirmation, used files name their pages with links and keep no Delete, without scripts, 360 pixels.\n",
	);
} finally {
	await browser.close();
}
