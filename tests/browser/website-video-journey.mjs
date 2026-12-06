import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { resolve } from "node:path";
import { connectLocalBrowser } from "./local-browser.mjs";

// The website owns videos as it owns images: the Mediateca uploads them in resumable parts, each a
// card with its progress and preparation; any video field chooses one; an unused one is deleted.
const origin = process.env.CMS_BROWSER_ORIGIN;
const createRequests = [];
const browser = await connectLocalBrowser(
	origin,
	process.env.CMS_BROWSER_DEBUG_URL,
	(method, params) => {
		if (method === "Network.requestWillBeSent" && params.request.method === "POST")
			createRequests.push(new URL(params.request.url).pathname);
	},
);
const { command, evaluate, navigate, ready, setFiles, browserErrors } = browser;
const record = "/records/project/10000000000000000000000000000001";
const worker = () =>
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

try {
	await command("Page.enable");
	await command("Runtime.enable");
	await command("Network.enable");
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

	// The upload says both allowances in one line and offers the website first.
	await navigate("/media", "#media-files");
	await evaluate("document.querySelector('#media-upload').open=true");
	assert.match(
		await evaluate(
			"document.querySelector('#media-upload form p.admin-meta').textContent",
		),
		/^Images up to 40 MB, videos up to [\d.]+ MB\.$/,
	);
	assert.deepEqual(
		await evaluate(
			"[document.querySelector('#media-owner').value, document.querySelector('[data-media-upload-start]').hidden, document.querySelector('[data-native-upload-start]').hidden]",
		),
		["website", false, true],
		"the website is the first owner and the upload goes in parts",
	);
	// Every card the page creates is recorded, to see its progress and its preparation.
	await evaluate(`(() => {
		window.__cards = [];
		new MutationObserver(() => {
			for (const card of document.querySelectorAll('[data-upload-card]')) {
				window.__cards.push({name: card.querySelector('strong')?.textContent, progress: !!card.querySelector('progress'), state: card.querySelector('[data-media-state]')?.textContent ?? null, card: card.dataset.mediaCard});
			}
		}).observe(document.querySelector('[data-media-upload-cards]').closest('main') ?? document.body, {subtree: true, childList: true, attributes: true, characterData: true});
	})()`);
	await setFiles("#media-files", [
		resolve("tests/fixtures/video/prepared.mp4"),
		resolve("tests/fixtures/video/prepared.webm"),
	]);
	await evaluate("document.querySelector('[data-media-upload-start]').click()");
	await ready(
		"document.querySelectorAll('[data-upload-card][data-media-id]').length===2",
		40000,
	);
	assert.equal(await evaluate("location.pathname"), "/media", "the page stays");
	assert.ok(
		createRequests.filter((path) => path === "/api/media-uploads").length >= 2,
		"each video starts a resumable website upload",
	);
	const seen = await evaluate("window.__cards");
	for (const name of ["prepared.mp4", "prepared.webm"]) {
		assert.ok(
			seen.some((card) => card.name === name && card.progress),
			`${name} showed its progress`,
		);
		assert.ok(
			seen.some(
				(card) => card.name === name && /^Being prepared\./.test(card.state ?? ""),
			),
			`${name} said it was being prepared`,
		);
	}
	const ids = await evaluate(
		"Object.fromEntries([...document.querySelectorAll('[data-upload-card][data-media-id]')].map(c=>[c.querySelector('strong').textContent, c.dataset.mediaId]))",
	);
	assert.deepEqual(
		await evaluate(
			"[...document.querySelectorAll('[data-upload-card]')].map(c=>c.querySelector('strong').textContent)",
		),
		["prepared.webm", "prepared.mp4"],
		"the new cards lead the grid, newest first as the library lists them",
	);
	// Preparation is the ordinary worker's; the cards learn it by themselves.
	worker();
	await ready(
		"[...document.querySelectorAll('[data-upload-card]')].every(c=>c.dataset.mediaCard==='ready' && c.querySelector('.admin-media-card__duration'))",
		40000,
	);
	assert.match(
		await evaluate(
			"document.querySelector('[data-upload-card] .admin-media-card__duration').textContent",
		),
		/^Video, \d+:\d{2}$/,
		"a ready video card says how long it lasts",
	);

	// The library, reloaded, shows the same: a frame or the play sign, the length, no other words.
	await navigate("/media", ".admin-media-grid");
	const card = `[data-media-card] a[href="/media/${ids["prepared.mp4"]}"]`;
	assert.deepEqual(
		await evaluate(
			`(()=>{const a=document.querySelector(${JSON.stringify(card)});const li=a.closest('li');return [li.dataset.mediaCard, !!a.querySelector('[data-video-thumbnail]'), !!a.querySelector('.admin-media-card__duration'), li.querySelectorAll('p').length]})()`,
		),
		["ready", true, true, 0],
	);
	assert.ok(
		await evaluate(
			`fetch('/media?show=videos').then(r=>r.text()).then(h=>!!new DOMParser().parseFromString(h,'text/html').querySelector(${JSON.stringify(card)}))`,
		),
		"the Videos filter lists the website's videos",
	);
	// The file's page: the website owns it, nothing uses it yet, and it can be deleted.
	await navigate(`/media/${ids["prepared.mp4"]}`, ".admin-media-usage");
	assert.deepEqual(
		await evaluate(
			"[!!document.querySelector('[name=_website_owner]'), !!document.querySelector('.admin-media-delete'), !!document.querySelector('video[data-video-player]')]",
		),
		[false, true, true],
		"a website video offers no Keep for website, plays, and can be deleted",
	);

	// An image sent the same way opens its description card under the form.
	await navigate("/media", "#media-files");
	await evaluate("document.querySelector('#media-upload').open=true");
	await setFiles("#media-files", [
		resolve(
			"profiles/reference-studio/fixtures/media/d0000000000000000000000000000002-display_1600_webp.webp",
		),
	]);
	await evaluate("document.querySelector('[data-media-upload-start]').click()");
	await ready(
		"document.querySelector('[data-upload-card][data-media-id]') && !document.querySelector('[data-upload-descriptions]').hidden && document.querySelector('[data-upload-descriptions] [data-media-description]')",
		40000,
	);
	assert.equal(
		await evaluate(
			"document.querySelector('[data-upload-descriptions] [data-media-description]').dataset.mediaDescription",
		),
		await evaluate("document.querySelector('[data-upload-card]').dataset.mediaId"),
		"the card describes the image just uploaded",
	);
	// A record's video field chooses it from the library in one activation.
	await navigate(record, "#field-trailer");
	const original = await evaluate(
		"({video: document.querySelector('[name=trailer__video]').value, poster: document.querySelector('[name=trailer__poster]').value})",
	);
	if (original.video !== "") {
		await evaluate(
			"document.querySelector('#field-trailer [data-video-clear=video]').click()",
		);
	}
	await evaluate(
		`document.querySelector('#field-trailer [data-video-browse=video]').open=true;document.querySelector('#field-trailer [name=_query_trailer__video]').value='prepared.mp4'`,
	);
	const choice = `[value="select-video:trailer:${ids["prepared.mp4"]}"]`;
	if (!(await evaluate(`!!document.querySelector(${JSON.stringify(choice)})`))) {
		await evaluate(
			"document.documentElement.setAttribute('data-browser-reloading','');document.querySelector('#field-trailer [value=\"search:trailer:video\"]').click()",
		);
		await ready(
			`!document.documentElement.hasAttribute('data-browser-reloading') && document.readyState==='complete' && document.querySelector(${JSON.stringify(choice)})`,
		);
	}
	await evaluate(`document.querySelector(${JSON.stringify(choice)}).click()`);
	assert.equal(
		await evaluate("document.querySelector('[name=trailer__video]').value"),
		ids["prepared.mp4"],
		"one activation puts the website video in the field",
	);
	// A video needs its poster; the fixture's image is found by its name when other journeys filled the first page.
	if (
		(await evaluate("document.querySelector('[name=trailer__poster]').value")) === ""
	) {
		const poster = "d0000000000000000000000000000003";
		const posterChoice = `[value="select-poster:trailer:${poster}"]`;
		if (
			!(await evaluate(`!!document.querySelector(${JSON.stringify(posterChoice)})`))
		) {
			const name = await evaluate(
				`fetch('/media/${poster}').then(r=>r.text()).then(h=>new DOMParser().parseFromString(h,'text/html').querySelector('[name=name]').value)`,
			);
			await evaluate(
				`document.querySelector('#field-trailer [name=_query_trailer__poster]').value=${JSON.stringify(name)};document.documentElement.setAttribute('data-browser-reloading','');document.querySelector('#field-trailer [value="search:trailer:poster"]').click()`,
			);
			await ready(
				`!document.documentElement.hasAttribute('data-browser-reloading') && document.readyState==='complete' && document.querySelector(${JSON.stringify(posterChoice)})`,
			);
		}
		await evaluate(
			`document.querySelector('#field-trailer [data-video-browse=poster]').open=true;document.querySelector(${JSON.stringify(posterChoice)}).click()`,
		);
		assert.equal(
			await evaluate("document.querySelector('[name=trailer__poster]').value"),
			poster,
		);
	}
	assert.equal(
		await evaluate("document.querySelector('[name=trailer__video]').value"),
		ids["prepared.mp4"],
		"the chosen video stays in the field while its poster is found",
	);
	await ready(
		`fetch(location.pathname).then(r=>r.text()).then(h=>new DOMParser().parseFromString(h,'text/html').querySelector('[name=trailer__video]').value===${JSON.stringify(ids["prepared.mp4"])})`,
		40000,
	);
	await navigate(`/media/${ids["prepared.mp4"]}`, ".admin-media-usage");
	assert.ok(
		await evaluate(
			`!!document.querySelector('.admin-media-usage a[href^="${record}"]') && !document.querySelector('.admin-media-delete')`,
		),
		"the used video names its page and offers no Delete",
	);

	// The unused one is deleted like an image: one quiet disclosure that is the confirmation.
	await navigate(`/media/${ids["prepared.webm"]}`, ".admin-media-delete");
	await evaluate("document.querySelector('.admin-media-delete > summary').click()");
	await evaluate(
		"document.documentElement.setAttribute('data-browser-reloading','');document.querySelector('button[form=media-delete-form]').click()",
	);
	await ready(
		"!document.documentElement.hasAttribute('data-browser-reloading') && location.pathname==='/media' && document.querySelector('.admin-notice[role=status]')",
	);
	assert.equal(
		await evaluate("document.querySelector('.admin-notice[role=status]').textContent"),
		"1 file deleted.",
	);
	assert.equal(
		await evaluate(`fetch('/media/${ids["prepared.webm"]}').then(r=>r.status)`),
		404,
	);

	// The record returns to what it held, so later journeys find their fixture.
	await navigate(record, "#field-trailer");
	await evaluate(
		`for(const [name,value] of Object.entries(${JSON.stringify({ trailer__video: original.video, trailer__poster: original.poster })})){const input=document.querySelector('[name="'+name+'"]');input.value=value;input.dispatchEvent(new Event('input',{bubbles:true}))}`,
	);
	await ready(
		`fetch(location.pathname).then(r=>r.text()).then(h=>{const d=new DOMParser().parseFromString(h,'text/html');return d.querySelector('[name=trailer__video]').value===${JSON.stringify(original.video)} && d.querySelector('[name=trailer__poster]').value===${JSON.stringify(original.poster)}})`,
		40000,
	);

	// The upload and its cards fit a phone.
	await command("Emulation.setDeviceMetricsOverride", {
		width: 360,
		height: 800,
		deviceScaleFactor: 1,
		mobile: false,
	});
	await navigate("/media", ".admin-media-grid");
	await evaluate("document.querySelector('#media-upload').open=true");
	assert.ok(
		await evaluate("document.documentElement.scrollWidth <= window.innerWidth"),
		"the Mediateca fits 360 pixels",
	);
	await command("Emulation.clearDeviceMetricsOverride");
	// The deleted page answering 404 is the check above, not a page error.
	assert.deepEqual(
		browserErrors.filter((error) => !error.includes(ids["prepared.webm"])),
		[],
	);
	console.log(
		"PASS website videos: Mediateca upload for the website in resumable parts with per-file cards, progress, preparation and length; Videos filter; an image description card under the form; no Keep for website; one-activation choice in a record's video field; used video names its page; unused website video deleted; 360 pixels.",
	);
} finally {
	await browser.close();
}
