import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { readFileSync, writeFileSync } from "node:fs";
import { basename, resolve } from "node:path";
import { connectLocalBrowser } from "./local-browser.mjs";

const origin = process.env.CMS_BROWSER_ORIGIN;
let chooserOpened = null;
// Leave-page questions the browser asked; the harness answers them.
const dialogs = [];
const browser = await connectLocalBrowser(
	origin,
	process.env.CMS_BROWSER_DEBUG_URL,
	(method, params) => {
		if (method === "Page.fileChooserOpened") chooserOpened?.(params);
		if (method === "Page.javascriptDialogOpening") dialogs.push(params.type);
	},
);
const { command, evaluate, ready, navigate, setFiles, browserErrors } = browser;
const path = "/records/project/10000000000000000000000000000001";
const input = "#media-upload-files-gallery";
const panel = '[data-upload-field="gallery"]';
const files = [2, 1].map((number) =>
	resolve(
		`profiles/reference-studio/fixtures/media/d000000000000000000000000000000${number}-display_1600_webp.webp`,
	),
);
const idsExpression =
	"Array.from(document.querySelectorAll('#field-gallery .admin-selections input[name=\"gallery[]\"]')).map(i=>i.value)";
const ids = () => evaluate(idsExpression);
/** Without scripts, Upload images opens the native form in place. */
async function chooseNativeFiles(paths) {
	await evaluate(
		"(()=>{const choice=document.querySelector('#field-gallery details.admin-picker__upload');if(!choice.open)choice.querySelector(':scope > summary').click()})()",
	);
	assert.equal(
		await evaluate(
			"document.querySelector('#media-upload-files-gallery').checkVisibility()",
		),
		true,
		"Upload images reveals the native input",
	);
	await setFiles(input, paths);
}
/** With scripts, Upload images is one button: it opens the file chooser and choosing uploads. */
async function uploadFiles(paths) {
	const choose = "#field-gallery [data-media-upload-choose]";
	await ready(`document.querySelector(${JSON.stringify(choose)})?.checkVisibility()`);
	assert.equal(
		await evaluate(
			"!document.querySelector('#field-gallery details.admin-picker__browse') && !document.querySelector('#field-gallery details.admin-picker__upload') && !document.querySelector('#media-upload-files-gallery').checkVisibility()",
		),
		true,
		"no disclosure or file input stands before the upload button",
	);
	await command("Page.setInterceptFileChooserDialog", { enabled: true });
	const opened = new Promise((resolve) => {
		chooserOpened = resolve;
	});
	await evaluate(`document.querySelector(${JSON.stringify(choose)}).click()`);
	const chooser = await opened;
	chooserOpened = null;
	assert.equal(chooser.mode, "selectMultiple", "a gallery accepts several files");
	await command("DOM.setFileInputFiles", {
		backendNodeId: chooser.backendNodeId,
		files: paths,
	});
	await command("Page.setInterceptFileChooserDialog", { enabled: false });
}
function worker() {
	execFileSync(
		"php",
		[
			"tools/conventional-media-worker.php",
			`--config=${process.env.CMS_BROWSER_WORKER_CONFIG}`,
			"--max-jobs=10",
			"--max-seconds=30",
			"--worker-id=field-browser",
		],
		{ timeout: 40000 },
	);
}
try {
	await command("Page.enable");
	await command("Runtime.enable");
	await command("Log.enable");
	await command("Emulation.setDeviceMetricsOverride", {
		width: 360,
		height: 800,
		deviceScaleFactor: 1,
		mobile: false,
	});
	await command("Page.navigate", { url: origin + "/login" });
	await ready(
		"document.readyState==='complete' && (document.querySelector('[name=login]') || document.querySelector('.admin-navigation'))",
	);
	if (await evaluate("!!document.querySelector('[name=login]')")) {
		await evaluate(
			"document.querySelector('[name=login]').value='admin@portable.test';document.querySelector('[name=password]').value='portable-cms-local';document.querySelector('form').requestSubmit()",
		);
		await ready(
			"location.pathname==='/' && document.querySelector('.admin-navigation')",
		);
	}
	await navigate(path, input);
	assert.equal(
		await evaluate(
			"!document.querySelector('#media-upload-files-gallery').checkVisibility()",
		),
		true,
		"the field uploader starts collapsed",
	);
	const initial = await ids();
	let original = initial;
	const title = await evaluate("document.querySelector('#field-title-ca').value");
	let revision = await evaluate("document.querySelector('[name=_revision]').value");
	await evaluate(
		"const t=document.querySelector('#field-title-ca');t.value='Unsaved upload title';t.dispatchEvent(new Event('input',{bubbles:true}))",
	);
	// A transfer that fails before any file completes says so in the file's row and keeps the way to retry.
	await evaluate(
		"(()=>{const send=window.fetch.bind(window);let failed=false;window.fetch=(url,options)=>{if(!failed && String(url).startsWith('/api/records/') && options?.method==='POST'){failed=true;window.fetch=send;return Promise.reject(new TypeError('Failed to fetch'))}return send(url,options)}})()",
	);
	await uploadFiles([files[0]]);
	await ready(
		"document.querySelector('#field-gallery [data-upload-row] .admin-field__error')",
	);
	assert.equal(
		await evaluate(
			"document.querySelector('#field-gallery [data-upload-row] .admin-field__error').textContent",
		),
		"The upload failed. Upload it again.",
		"a dropped connection is said in plain words with what to do",
	);
	assert.equal(
		await evaluate(
			"document.activeElement===document.querySelector('#field-gallery [data-media-upload-choose]')",
		),
		true,
		"the upload button keeps the focus for another try",
	);
	assert.deepEqual(await ids(), original, "nothing joins the field");
	// Interrupt the second transfer. The first completed upload must still join the field.
	await evaluate(
		"(()=>{const send=window.fetch.bind(window);let count=0;window.fetch=(url,options)=>{if(String(url).startsWith('/api/records/') && options?.method==='POST'){count++;if(count===1)return new Promise(resolve=>{window.resumeFieldUpload=()=>resolve(send(url,options))});if(count===2)return Promise.reject(new Error('Interrupted field batch'))}return send(url,options)}})()",
	);
	await uploadFiles(files);
	await ready("typeof window.resumeFieldUpload==='function'");
	revision = await evaluate("document.querySelector('[name=_revision]').value");
	assert.equal(
		await evaluate(
			"document.querySelector('[data-upload-field=gallery]').dataset.recordRevision",
		),
		revision,
		"automatic keeping refreshes the uploader's revision without replacing its controls",
	);
	assert.deepEqual(
		await evaluate(
			"Array.from(document.querySelectorAll('#field-gallery [data-upload-row]')).map(row=>[row.lastChild.textContent,!!row.querySelector('progress')])",
		),
		files.map((file) => [basename(file), true]),
		"each chosen file is a row of the field with its own progress",
	);
	const blocked = await evaluate(
		"Array.from(document.querySelectorAll('[data-editorial-form] [data-media-upload-start]')).map(b=>b.disabled)",
	);
	assert.ok(
		blocked.length >= 2 && blocked.every(Boolean),
		"record upload panels cannot submit overlapping batches",
	);
	await evaluate("window.resumeFieldUpload()");
	await ready(
		`document.querySelector('[data-media-upload-result]') && document.querySelector('[data-validation-summary]') && (${idsExpression}).length===${original.length + 1}`,
	);
	const partial = await ids();
	assert.deepEqual(
		partial.slice(0, original.length),
		original,
		"existing selections keep their order after a partial upload",
	);
	assert.equal(
		await evaluate("document.querySelector('#field-title-ca').value"),
		"Unsaved upload title",
		"enhanced partial failure preserves other unsaved fields",
	);
	assert.equal(
		await evaluate("document.querySelector('[name=_revision]').value"),
		revision,
		"upload choices stay within the current editing revision",
	);
	await uploadFiles(files);
	await ready(
		`document.querySelector('[data-media-upload-result]') && !document.querySelector('[data-validation-summary]') && (${idsExpression}).length===${original.length + 2}`,
	);
	const completed = await ids();
	assert.deepEqual(
		completed.slice(0, partial.length),
		partial,
		"retry reuses the completed first image instead of duplicating it",
	);
	assert.deepEqual(
		await evaluate(
			"Array.from(document.querySelectorAll('#field-gallery .admin-selections > li > span:not(.admin-thumbnail):not(.admin-selection__actions)')).slice(-2).map(e=>e.firstChild.textContent.trim())",
		),
		files.map((file) => basename(file)),
		"appended images follow file order rather than library or completion order",
	);
	assert.equal(
		await evaluate("document.querySelector('#field-title-ca').value"),
		"Unsaved upload title",
	);
	const preparing = await evaluate(
		"Array.from(document.querySelectorAll('#field-gallery [data-media-pending] [data-media-state]')).map(state=>state.textContent)",
	);
	assert.equal(preparing.length, 2, "both new images are waiting");
	for (const line of preparing)
		assert.match(
			line,
			/^Being prepared\. Ready in (?:a few minutes|about \d+ minutes?)\.$/,
			"new images say when they will be ready, not an engine state",
		);
	// The row is the one place that says an image still needs describing; while it is prepared, quietly.
	assert.deepEqual(
		await evaluate(
			"Array.from(document.querySelectorAll('#field-gallery [data-media-pending] [data-description-warning]')).map(line=>[line.className,line.hidden])",
		),
		[
			["admin-meta", false],
			["admin-meta", false],
		],
	);
	assert.equal(
		await evaluate(
			"document.querySelectorAll('#field-gallery [data-description-cards] [data-description-warning]').length",
		),
		0,
		"the description cards below do not repeat it",
	);
	// The descriptions island hides the Save button once it mounts after the reload.
	await ready(
		"document.querySelector('#field-gallery [data-upload-descriptions] button[type=submit]')?.checkVisibility() === false",
	);
	assert.equal(
		await evaluate(
			"document.querySelector('#field-gallery [data-upload-descriptions] button[type=submit]').checkVisibility()",
		),
		false,
		"descriptions keep themselves without a Save button",
	);
	// Waiting for preparation is not a failed save: the rest of the record is kept.
	await ready(
		"document.querySelector('[data-save-status]').textContent.startsWith('Saved at ') && document.querySelector('[data-keep-retry]')?.hidden !== false",
	);
	assert.equal(
		await evaluate("document.querySelectorAll('[data-keep-error]').length"),
		0,
		"and puts no error under the field",
	);
	worker();
	await ready(
		"!document.querySelector('#field-gallery [data-media-pending]') && document.querySelectorAll('#field-gallery .admin-selections img.admin-thumbnail').length>=2",
		40000,
	);
	const described = completed.at(-1);
	const describedLine = `document.querySelector('#field-gallery .admin-selection [data-description-warning="${described}"]')`;
	assert.deepEqual(
		await evaluate(`[${describedLine}.className,${describedLine}.hidden]`),
		["admin-field__error", false],
		"a ready image without a description asks for one before publishing",
	);
	await evaluate(
		`for(const control of document.querySelectorAll('[name^="description_${described}__alternativeText__"]')){control.value='A described upload';control.dispatchEvent(new Event('input',{bubbles:true}))}`,
	);
	// Descriptions keep themselves like the record, and the row reflects them at once.
	await ready(
		`document.querySelector('#field-gallery [data-descriptions-status]').textContent.startsWith('Saved at ') && ${describedLine}.hidden`,
	);
	// Once prepared, the images are kept with the record without any action.
	await ready(
		`fetch(location.pathname).then(r=>r.text()).then(h=>new DOMParser().parseFromString(h,'text/html').querySelectorAll('#field-gallery input[name="gallery[]"]').length===${completed.length})`,
	);
	// A value keeping refuses does not stop an upload into another field: the image joins and
	// is kept with the rest, and the refused value keeps its place and its error.
	const titleMaximum = await evaluate(
		"document.querySelector('#field-title-ca').maxLength",
	);
	await evaluate(
		`(()=>{const t=document.querySelector('#field-title-ca');t.value='x'.repeat(${titleMaximum + 1});t.dispatchEvent(new Event('input',{bubbles:true}));t.dispatchEvent(new FocusEvent('focusout',{bubbles:true}))})()`,
	);
	await ready("!!document.querySelector('#keep-error-title')");
	const asked = dialogs.length;
	await uploadFiles([
		resolve(
			"profiles/reference-studio/fixtures/media/d0000000000000000000000000000003-display_960_webp.webp",
		),
	]);
	await ready(
		`document.readyState==='complete' && (${idsExpression}).length===${completed.length + 1} && !!document.querySelector('#keep-error-title')`,
	);
	assert.equal(
		await evaluate("document.querySelector('#field-title-ca').value.length"),
		titleMaximum + 1,
		"the refused title stays on the page",
	);
	assert.equal(
		dialogs.length,
		asked,
		"the upload carries the title, so leaving asks nothing",
	);
	worker();
	await ready(
		`fetch(location.pathname).then(r=>r.text()).then(h=>new DOMParser().parseFromString(h,'text/html').querySelectorAll('#field-gallery input[name="gallery[]"]').length===${completed.length + 1})`,
		40000,
	);
	original = await ids();
	revision = await evaluate("document.querySelector('[name=_revision]').value");
	// The native path submits the entire form, including unrelated unsaved text.
	await command("Emulation.setScriptExecutionDisabled", { value: true });
	await navigate(path, input);
	assert.equal(
		await evaluate(
			"!document.querySelector('#media-upload-files-gallery').checkVisibility()",
		),
		true,
		"the native uploader also starts hidden until chosen",
	);
	assert.deepEqual(
		await ids(),
		original,
		"scripted field selections are kept once their media are prepared",
	);
	await evaluate(
		"document.querySelector('#field-title-ca').value='Native unsaved title'",
	);
	await chooseNativeFiles([files[0]]);
	await evaluate(
		`document.querySelector('[data-editorial-form]').requestSubmit(document.querySelector(${JSON.stringify(panel + " [data-native-upload-start]")}))`,
	);
	await ready(
		`location.pathname.endsWith('/upload') && document.querySelector('[data-media-upload-result]') && (${idsExpression}).length===${original.length + 1}`,
	);
	const native = await ids();
	assert.equal(
		await evaluate(
			"document.querySelectorAll('[data-description-cards] [data-media-description]').length",
		),
		1,
		"native field uploads retain immediate description controls",
	);
	assert.equal(
		await evaluate(
			"new FormData(document.querySelector('[data-editorial-form]')).has('media_ids[]')",
		),
		false,
		"description metadata is separate from the pending record",
	);
	const targetsBefore = new Set(
		(await command("Target.getTargets")).targetInfos.map((target) => target.targetId),
	);
	await evaluate(
		`document.querySelector('[name="description_${native.at(-1)}__alternativeText__ca"]').value='Native image alternative';document.querySelector('[data-upload-descriptions]:not([hidden]) button').click()`,
	);
	await ready(
		`fetch('/media/descriptions?ids=${native.at(-1)}',{headers:{Accept:'application/json'}}).then(r=>r.json()).then(v=>v.items?.[0]?.text.translations.some(t=>t.locale==='ca' && t.alternativeText==='Native image alternative'))`,
	);
	const descriptionTabs = (await command("Target.getTargets")).targetInfos.filter(
		(target) =>
			!targetsBefore.has(target.targetId) &&
			target.url.startsWith(`${origin}/media/descriptions`),
	);
	assert.equal(descriptionTabs.length, 1, "native metadata saves open a separate tab");
	for (const target of descriptionTabs)
		await command("Target.closeTarget", { targetId: target.targetId });
	assert.deepEqual(
		await ids(),
		native,
		"native description saves retain pending field choices",
	);
	assert.deepEqual(
		native.slice(0, original.length),
		original,
		"native uploads append after the saved selection",
	);
	assert.equal(
		await evaluate("document.querySelector('#field-title-ca').value"),
		"Native unsaved title",
		"native upload preserves unrelated input",
	);
	assert.equal(
		await evaluate("document.querySelector('[name=_revision]').value"),
		revision,
		"native uploads are transient too",
	);
	worker();
	await evaluate(
		`document.querySelector('[value="remove:gallery:${original[0]}"]').click()`,
	);
	await ready(`!(${idsExpression}).includes(${JSON.stringify(original[0])})`);
	const beforePick = await ids();
	await evaluate(
		"document.querySelector('#field-gallery details.admin-picker__library > summary').click()",
	);
	const pick = await evaluate(
		"(()=>{const button=document.querySelector('#field-gallery .admin-picker__pick');button.focus();return document.activeElement===button?button.value.split(':')[2]:null})()",
	);
	assert.ok(pick, "a ready library image is one focusable button");
	assert.equal(
		await evaluate("document.querySelectorAll('[name=\"_pick_gallery[]\"]').length"),
		0,
		"there is nothing to tick before adding",
	);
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
	await ready(`(${idsExpression}).length===${beforePick.length + 1}`);
	assert.deepEqual(
		await ids(),
		[...beforePick, pick],
		"activating a library image from the keyboard adds it at once",
	);
	assert.equal(
		await evaluate(
			"document.querySelector('#field-gallery details.admin-picker__library').open",
		),
		false,
		"the chooser closes after the pick",
	);
	assert.equal(
		await evaluate("document.querySelector('#field-title-ca').value"),
		"Native unsaved title",
		"picking preserves the form too",
	);
	await evaluate(`document.querySelector('[value="remove:gallery:${pick}"]').click()`);
	await ready(`!(${idsExpression}).includes(${JSON.stringify(pick)})`);
	assert.deepEqual(await ids(), beforePick, "removing the row undoes the pick");
	const removed = native.at(-1);
	await evaluate(
		`document.querySelector('[value="remove:gallery:${removed}"]').click()`,
	);
	await ready(`!(${idsExpression}).includes(${JSON.stringify(removed)})`);
	await navigate(`/media/${removed}`, "[name=name]");
	assert.equal(
		await evaluate("!!document.querySelector('[name=name]')"),
		true,
		"removal keeps the image in the library",
	);
	await navigate(path, input);
	assert.deepEqual(
		await ids(),
		original,
		"no-script field operations require an explicit Save",
	);
	assert.equal(
		await evaluate("document.querySelector('#field-title-ca').value"),
		"Unsaved upload title",
		"no-script edits do not replace the automatically kept title",
	);
	assert.equal(
		await evaluate("document.documentElement.scrollWidth<=innerWidth+1"),
		true,
		"field uploads and bulk selection fit a narrow screen",
	);
	assert.deepEqual(
		browserErrors,
		[],
		"upload and picker interactions have no browser errors",
	);
	await evaluate(`(() => {
		document.querySelector('#field-title-ca').value=${JSON.stringify(title)};
		for (const input of document.querySelectorAll('[name="gallery[]"]')) input.remove();
		const form=document.querySelector('[data-editorial-form]');
		for(const id of ${JSON.stringify(initial)}) { const input=document.createElement('input');input.type='hidden';input.name='gallery[]';input.value=id;form.append(input); }
		form.requestSubmit(document.querySelector('[data-record-save]'));
	})()`);
	await ready(
		`document.querySelector('[name=_revision]')?.value!==${JSON.stringify(revision)} && document.readyState==='complete'`,
	);
	// Without scripts a new entry uploads from the start too: the upload keeps the entry, then its
	// image joins the field of the entry's own form, and Save keeps both.
	await navigate("/records/project/new", input);
	assert.equal(
		await evaluate(
			`document.querySelector(${JSON.stringify(`${panel} [data-native-upload-start]`)}).getAttribute('formaction')`,
		),
		"/records/project/new/upload",
	);
	await chooseNativeFiles([files[1]]);
	await evaluate(
		`document.querySelector('[data-editorial-form]').requestSubmit(document.querySelector(${JSON.stringify(`${panel} [data-native-upload-start]`)}))`,
	);
	await ready(
		`location.pathname==='/records/project/new/upload' && document.querySelector('[data-media-upload-result]') && (${idsExpression}).length===1`,
	);
	const fresh = await evaluate(
		"document.querySelector('[data-editorial-form]').getAttribute('action')",
	);
	assert.match(
		fresh,
		/^\/records\/project\/[a-f0-9]{32}$/,
		"the form now belongs to the kept entry",
	);
	await evaluate(
		"document.querySelectorAll('[name^=title__]').forEach(t=>{t.value='New entry with an image'});document.querySelector('[data-editorial-form]').requestSubmit(document.querySelector('[data-record-save]'))",
	);
	await ready(
		`location.pathname===${JSON.stringify(fresh)} && document.readyState==='complete'`,
	);
	assert.equal(
		(await ids()).length,
		1,
		"Save keeps the uploaded image with the new entry",
	);
	worker();
	// Work still queued, as before Cron passes: three library images, each with its 480 and 1600 pixel
	// widths. With the upload below and its widths, more than the requests the page makes for its own
	// row prepare.
	await command("Emulation.setScriptExecutionDisabled", { value: false });
	assert.equal(
		await evaluate(`(async()=>{
			const form=new FormData();form.append('_csrf',document.querySelector('[name=_csrf]').value);form.append('owner','website');
			for (const colour of ['#6f806a','#806a6f','#6a6f80']) {
				const canvas=document.createElement('canvas');canvas.width=1700;canvas.height=1100;
				const context=canvas.getContext('2d');context.fillStyle=colour;context.fillRect(0,0,1700,1100);
				form.append('images[]',await new Promise((resolve)=>canvas.toBlob(resolve,'image/png')),'Queued.png');
			}
			return (await fetch('/media/upload',{method:'POST',body:form})).ok;
		})()`),
		true,
		"library uploads wait for preparation",
	);
	// A host without post-response work prepares an upload when the page asks, before it answers.
	const config = process.env.CMS_BROWSER_WORKER_CONFIG;
	const scheduledConfig = readFileSync(config, "utf8");
	writeFileSync(
		config,
		scheduledConfig.replace(
			'"mediaWakeStrategy": "cron_only"',
			'"mediaWakeStrategy": "post_response"',
		),
	);
	try {
		await command("Emulation.setScriptExecutionDisabled", { value: false });
		await navigate(path, input);
		assert.equal(
			await evaluate(
				`document.querySelector(${JSON.stringify(panel)}).hasAttribute('data-media-wake')`,
			),
			true,
			"the field knows to ask for preparation",
		);
		const known = await ids();
		await uploadFiles([
			resolve(
				"profiles/reference-studio/fixtures/media/d0000000000000000000000000000003-display_1600_webp.webp",
			),
		]);
		await ready(`(${idsExpression}).length===${known.length + 1}`, 30000);
		for (const line of await evaluate(
			"Array.from(document.querySelectorAll('#field-gallery [data-media-pending] [data-media-state]')).map(state=>state.textContent)",
		))
			assert.equal(
				line,
				"Being prepared. Ready in a moment.",
				"a file the page asks for is ready in a moment",
			);
		await ready(
			`!document.querySelector('#field-gallery [data-media-pending]') && document.querySelectorAll('#field-gallery .admin-selections img.admin-thumbnail').length>=${known.length + 1}`,
			20000,
		);
		// The page keeps asking after its own row is ready, until no media work (the extra widths) remains.
		await ready(
			"sessionStorage.getItem('utsuri-portable-cms:media-uploaded')===null",
			30000,
		);
		assert.equal(
			await evaluate(
				"fetch('/api/jobs/wake',{method:'POST',headers:{Accept:'application/json','X-CSRF-Token':document.querySelector('[data-media-wake]').dataset.csrfToken}}).then(r=>r.text())",
			),
			'{"accepted":true,"prepared":0,"remaining":0}',
			"nothing is left to prepare once the page stops asking",
		);
		assert.doesNotMatch(
			await evaluate("fetch('/').then(r=>r.text())"),
			/The latest upload is (queued|processing)/,
			"so the overview says nothing waits",
		);
		assert.deepEqual(browserErrors, [], "asking for preparation has no browser errors");
		const added = (await ids()).find((id) => !known.includes(id));
		await ready(
			`fetch(location.pathname).then(r=>r.text()).then(h=>new DOMParser().parseFromString(h,'text/html').querySelectorAll('#field-gallery input[name="gallery[]"]').length===${known.length + 1})`,
		);
		await evaluate(
			`document.querySelector('[value="remove:gallery:${added}"]').click()`,
		);
		await ready(
			`fetch(location.pathname).then(r=>r.text()).then(h=>new DOMParser().parseFromString(h,'text/html').querySelectorAll('#field-gallery input[name="gallery[]"]').length===${known.length})`,
		);
	} finally {
		writeFileSync(config, scheduledConfig);
	}
	// With scripts, a new entry with a typed title uploads in one step: the title and the entry are
	// kept first, and the image joins the field of the entry's own page.
	await navigate("/records/project/new", "#field-title-ca");
	await evaluate(
		"const t=document.querySelector('#field-title-ca');t.value='Typed before the upload';t.dispatchEvent(new Event('input',{bubbles:true}))",
	);
	await uploadFiles([files[0]]);
	await ready(
		`document.readyState==='complete' && /^\\/records\\/project\\/[a-f0-9]{32}$/.test(location.pathname) && (${idsExpression}).length===1`,
		30000,
	);
	assert.equal(
		await evaluate("document.querySelector('#field-title-ca').value"),
		"Typed before the upload",
	);
	await ready(
		`fetch(location.pathname).then(r=>r.text()).then(h=>new DOMParser().parseFromString(h,'text/html').querySelector('#field-title-ca').value==='Typed before the upload')`,
	);
	assert.deepEqual(browserErrors, [], "a new entry's upload has no browser errors");
	console.log(
		"PASS edited-field uploads: interrupted enhanced batch/resume, ordered native additions, preserved unsaved form/revision, one-activation library pick and undo, upload rows, preparation and failure states, preparation on request until nothing remains without the worker, library retention, new entries uploading from the start with and without scripts and 360px no-script use.",
	);
} catch (error) {
	process.stderr.write(
		`${JSON.stringify(await evaluate("({saved:document.querySelector('[data-save-status]')?.textContent, upload:[...document.querySelectorAll('[data-upload-field=gallery] [data-media-upload-status]')].map(n=>n.textContent), controls:[...document.querySelectorAll('[data-upload-field=gallery] [data-media-upload-start]')].map(n=>({disabled:n.disabled,hidden:n.hidden})), busy:document.querySelector('[data-editorial-form]')?.dataset.uploadBusy, errors:[...document.querySelectorAll('[data-keep-error]')].map(n=>n.textContent), revision:document.querySelector('[data-upload-field=gallery]')?.dataset.recordRevision})").catch(() => null))}\n`,
	);
	throw error;
} finally {
	await command("Emulation.setScriptExecutionDisabled", { value: false }).catch(
		() => {},
	);
	await browser.close();
}
