import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { resolve } from "node:path";
import { connectLocalBrowser } from "./local-browser.mjs";

const origin = process.env.CMS_BROWSER_ORIGIN ?? "http://localhost:4183";
const debug = process.env.CMS_BROWSER_DEBUG_URL ?? "http://127.0.0.1:9224";
const browser = await connectLocalBrowser(origin, debug);
const { command, evaluate, ready, navigate, browserErrors } = browser;
const owner = "/records/project/10000000000000000000000000000001";
const ids = ["d0000000000000000000000000000001", "d0000000000000000000000000000002"];
const files = ids.map((id) =>
	resolve(`profiles/reference-studio/fixtures/media/${id}-display_1600_webp.webp`),
);
const input = (id, field) =>
	`document.querySelector('[name="description_${id}__${field}"]')`;
async function submit(selector, submitter = "") {
	await evaluate(
		`document.documentElement.dataset.descriptionWaiting='1';const form=document.querySelector(${JSON.stringify(selector)});form.requestSubmit(${submitter ? `form.querySelector(${JSON.stringify(submitter)})` : ""})`,
	);
	await ready(
		"!document.documentElement.dataset.descriptionWaiting && document.readyState==='complete'",
		20000,
	);
}
async function chooseFiles(selector) {
	const { root } = await command("DOM.getDocument");
	const { nodeId } = await command("DOM.querySelector", {
		nodeId: root.nodeId,
		selector,
	});
	await command("DOM.setFileInputFiles", { nodeId, files });
}
/** Clears an image's description in every language, as for an upload nobody described. */
async function forget(id) {
	await evaluate(
		`(async()=>{const current=await fetch('/media/descriptions?ids=${id}',{headers:{Accept:'application/json'}}).then(r=>r.json());const body=new URLSearchParams({_csrf:document.querySelector('[name=_csrf]').value,_descriptions_end:'1'});body.append('media_ids[]','${id}');body.set('description_${id}__revision',current.items[0].revision);const response=await fetch('/media/descriptions',{method:'POST',headers:{Accept:'application/json'},body});if(!response.ok)throw new Error('Clearing the description failed')})()`,
	);
}
/**
 * A saved record opened later, whose image still lacks a description: the image is described in
 * its row without leaving the record. Without scripts its line leads to the image's page, which
 * leads back to the record, also once saved, and only ever to a record of this CMS.
 */
async function describeLater(id) {
	await forget(id);
	await navigate(owner, "[data-editorial-form]");
	const line = `document.querySelector('#field-gallery button[data-describe][data-description-warning="${id}"]')`;
	await ready(`${line} && !${line}.hidden`);
	const before = await evaluate(
		`[${line}.getAttribute('aria-expanded'),${line}.textContent,document.querySelectorAll('[data-media-description]').length]`,
	);
	assert.deepEqual(before.slice(0, 1), ["false"]);
	assert.match(before[1], /^Describe this image in .+ before publishing\.$/);
	assert.equal(before[2], 0, "nothing opens by itself on a later visit");
	await evaluate(`${line}.click()`);
	await ready(
		`document.querySelector('#describe-${id}') && document.activeElement===document.querySelector('#describe-${id} [name="description_${id}__alternativeText__ca"]')`,
	);
	assert.deepEqual(
		await evaluate(
			`[${line}.getAttribute('aria-expanded'),${line}.getAttribute('aria-controls'),document.querySelector('#describe-${id}').closest('li')===${line}.closest('li'),location.pathname]`,
		),
		["true", `describe-${id}`, true, owner],
		"the card opens in the image's row and the record stays open",
	);
	await evaluate(
		`for(const control of document.querySelectorAll('#describe-${id} [name^="description_${id}__alternativeText__"]')){control.value='Described later in its row';control.dispatchEvent(new Event('input',{bubbles:true}))}`,
	);
	await ready(
		`${line}.textContent==='Close the description' && document.querySelector('#describe-${id} [data-card-status]').textContent.startsWith('Saved at ')`,
	);
	// Escape closes the card; the described image's line goes and the focus moves to its details.
	for (const type of ["keyDown", "keyUp"])
		await command("Input.dispatchKeyEvent", {
			type,
			key: "Escape",
			code: "Escape",
			windowsVirtualKeyCode: 27,
		});
	await ready(`${line}.hidden && !document.querySelector('#describe-${id}')`);
	assert.equal(
		await evaluate(
			`document.activeElement===${line}.closest('li').querySelector('.admin-selection__link')`,
		),
		true,
	);
	await navigate(owner, "[data-editorial-form]");
	assert.equal(await evaluate(`${line}.hidden`), true, "the description was kept");
	await forget(id);
	const title = await evaluate("document.querySelector('#field-title-en').value");
	await command("Emulation.setScriptExecutionDisabled", { value: true });
	await navigate(owner, "[data-editorial-form]");
	const link = `document.querySelector('#field-gallery a[data-describe][data-description-warning="${id}"]')`;
	assert.equal(
		await evaluate(`${link}.getAttribute('href')`),
		`/media/${id}?from=${encodeURIComponent(owner)}`,
	);
	await evaluate(`${link}.click()`);
	await ready(
		`location.pathname==='/media/${id}' && document.readyState==='complete' && !!document.querySelector('.admin-back a')`,
	);
	const back =
		"[document.querySelector('.admin-back a').getAttribute('href'),document.querySelector('.admin-back a').textContent,!!document.querySelector('.admin-breadcrumbs')]";
	assert.deepEqual(
		await evaluate(back),
		[owner, `← Back to “${title}”`, false],
		"the image's page leads back to the record it was opened from, at the top",
	);
	await evaluate(
		"document.querySelector('[name=alternativeText__ca]').value='Described on its page';document.querySelector('.admin-media-detail').requestSubmit(document.querySelector('.admin-media-detail .admin-button--primary'))",
	);
	await ready(
		`location.pathname==='/media/${id}' && new URLSearchParams(location.search).get('from')===${JSON.stringify(owner)} && document.readyState==='complete' && document.querySelector('[name=alternativeText__ca]')?.value==='Described on its page'`,
	);
	assert.deepEqual(
		await evaluate(back),
		[owner, `← Back to “${title}”`, false],
		"saved, the page still leads back",
	);
	await evaluate("document.querySelector('.admin-back a').click()");
	await ready(
		`location.pathname===${JSON.stringify(owner)} && document.readyState==='complete' && !!${link}`,
	);
	assert.equal(await evaluate(`${link}.hidden`), true, "back on the record, described");
	// The way back only ever leads to a record of this CMS; anything else keeps the library trail.
	for (const from of [
		"https://example.com/",
		`//example.com${owner}`,
		`/records/project/${"f".repeat(32)}`,
		`/records/nothing/${owner.slice(-32)}`,
		`${owner}/delete`,
		"/media",
	]) {
		const address = `/media/${id}?from=${encodeURIComponent(from)}`;
		await command("Page.navigate", { url: origin + address });
		await ready(
			`location.pathname+location.search===${JSON.stringify(address)} && document.readyState==='complete' && !!document.querySelector('[name=name]')`,
		);
		assert.deepEqual(
			await evaluate(
				"[!!document.querySelector('.admin-back'),!!document.querySelector('.admin-breadcrumbs'),document.querySelector('[name=_from]')]",
			),
			[false, true, null],
			`no way back to ${from}`,
		);
	}
	await command("Emulation.setScriptExecutionDisabled", { value: false });
	await navigate(owner, "[data-editorial-form]");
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
	const originals = await evaluate(
		`fetch('/media/descriptions?ids=${ids.join(",")}',{headers:{Accept:'application/json'}}).then(r=>r.json()).then(v=>v.items)`,
	);
	await command("Emulation.setScriptExecutionDisabled", { value: true });
	await navigate("/media", ".admin-media-grid");
	// Upload is the primary action, filters sit beside the search, cards carry no state word, and the foot describes the selection.
	assert.equal(
		await evaluate(
			"document.querySelector('.admin-media-upload > summary').textContent",
		),
		"Upload",
	);
	assert.deepEqual(
		(
			await evaluate(
				"[...document.querySelectorAll('[data-media-filter]')].map(a=>a.dataset.mediaFilter)",
			)
		).slice(0, 2),
		["all", "images"],
	);
	assert.equal(await evaluate("document.body.textContent.includes('· ready')"), false);
	assert.equal(
		await evaluate(
			"document.querySelector('.admin-media-grid__foot button[name=_mode]').textContent",
		),
		"Describe selected",
	);
	await evaluate(
		`for(const id of ${JSON.stringify(ids)})document.querySelector('[name="media_ids[]"][value="'+id+'"]').checked=true`,
	);
	await submit('form[action="/media/descriptions"]', 'button[name="_mode"]');
	assert.equal(
		await evaluate("document.querySelectorAll('[data-media-description]').length"),
		2,
	);
	for (const [index, id] of ids.entries()) {
		await evaluate(
			`${input(id, "alternativeText__ca")}.value='Authored batch alternative ${index}';${input(id, "caption__en")}.value='Batch caption ${index}';${input(id, "credit__en")}.value='Batch author ${index}'`,
		);
	}
	await submit("[data-media-descriptions-form]");
	assert.equal(
		await evaluate(`${input(ids[1], "caption__en")}.value`),
		"Batch caption 1",
	);
	assert.equal(
		await evaluate(
			"[...document.querySelectorAll('[data-description-result]')].every(p=>p.textContent==='Description saved.')",
		),
		true,
	);
	// The ordinary detail page changes metadata between the bulk form's read and write.
	await evaluate(
		`(async()=>{const body=new URLSearchParams({_csrf:document.querySelector('[name=_csrf]').value,_revision:${input(ids[0], "revision")}.value,name:${JSON.stringify(originals[0].name)}});const response=await fetch('/media/${ids[0]}',{method:'POST',body});if(!response.ok)throw new Error('Concurrent edit failed')})()`,
	);
	await evaluate(`${input(ids[0], "caption__en")}.value='Unsaved concurrent caption'`);
	await submit("[data-media-descriptions-form]");
	assert.equal(
		await evaluate(`${input(ids[0], "caption__en")}.value`),
		"Unsaved concurrent caption",
	);
	assert.match(
		await evaluate("document.querySelector('[data-description-result]').textContent"),
		/changed/i,
	);
	await evaluate(
		`${input(ids[0], "alternativeText__ca")}.value='x'.repeat(501);document.querySelector('[data-media-descriptions-form]').noValidate=true`,
	);
	await submit("[data-media-descriptions-form]");
	assert.match(
		await evaluate("document.querySelector('[data-description-result]').textContent"),
		/500/,
	);
	assert.equal(
		await evaluate(`${input(ids[0], "alternativeText__ca")}.value.length`),
		501,
	);
	await evaluate(
		`${input(ids[0], "alternativeText__ca")}.value='';${input(ids[0], "decorative")}.checked=true`,
	);
	await submit("[data-media-descriptions-form]");
	assert.equal(await evaluate(`${input(ids[0], "decorative")}.checked`), true);
	assert.equal(
		await evaluate("document.querySelector('[data-description-warning]').hidden"),
		true,
	);
	// Native multi-file upload lands directly on the description form, before processing is required.
	await navigate("/media", "#media-files");
	await evaluate(
		"document.querySelector('#media-owner').value=[...document.querySelectorAll('#media-owner option')].find(o=>o.value.startsWith('project/10000000000000000000000000000001/')).value",
	);
	await chooseFiles("#media-files");
	await submit('form[action="/media/upload"]');
	assert.equal(
		await evaluate("document.querySelectorAll('[data-media-description]').length"),
		2,
	);
	assert.equal(
		await evaluate(
			"[...document.querySelectorAll('[data-description-warning]')].every(p=>!p.hidden)",
		),
		true,
	);
	const nativeIds = await evaluate(
		"[...document.querySelectorAll('[data-media-description]')].map(c=>c.dataset.mediaDescription)",
	);
	await evaluate(
		`for(const id of ${JSON.stringify(nativeIds)})document.querySelector('[name="description_'+id+'__alternativeText__ca"]').value='Native upload description'`,
	);
	await submit("[data-media-descriptions-form]");
	assert.equal(
		await evaluate(
			"[...document.querySelectorAll('[data-description-warning]')].every(p=>p.hidden)",
		),
		true,
	);
	await command("Emulation.setDeviceMetricsOverride", {
		width: 360,
		height: 800,
		deviceScaleFactor: 1,
		mobile: false,
	});
	assert.equal(
		await evaluate("document.documentElement.scrollWidth<=innerWidth"),
		true,
	);
	// The enhanced uploader keeps parent edits before uploading; descriptions remain separate.
	await command("Emulation.setScriptExecutionDisabled", { value: false });
	await navigate(owner, "[data-editorial-form]");
	const originalRecord = await evaluate(
		"[...new FormData(document.querySelector('[data-editorial-form]')).entries()]",
	);
	await evaluate(
		"const title=document.querySelector('[name=title__ca]');title.value='Unsaved parent title';title.dispatchEvent(new Event('input',{bubbles:true}))",
	);
	await chooseFiles("[data-media-upload-files]");
	await evaluate("document.querySelector('[data-media-upload-start]').click()");
	// The new images open their description cards in their own rows of the field.
	await ready(
		"document.readyState==='complete' && document.querySelector('[data-media-upload-result]') && document.querySelectorAll('#field-gallery li > [data-media-description]').length===2",
		20000,
	);
	const enhancedIds = await evaluate(
		"[...document.querySelectorAll('#field-gallery li > [data-media-description]')].map(c=>c.dataset.mediaDescription)",
	);
	const revision = await evaluate(
		"document.querySelector('[data-editorial-form] [name=_revision]').value",
	);
	assert.equal(
		await evaluate(
			`Array.from(document.querySelectorAll('#field-gallery input[name="gallery[]"]')).map(i=>i.value).filter(id=>${JSON.stringify(enhancedIds)}.includes(id)).length`,
		),
		2,
		"uploaded images are both selected and ready to describe",
	);
	assert.equal(
		await evaluate(
			"new FormData(document.querySelector('[data-editorial-form]')).has('media_ids[]')",
		),
		false,
	);
	assert.equal(
		await evaluate(
			"new FormData(document.getElementById('media-descriptions-form')).has('title__ca')",
		),
		false,
	);
	assert.equal(
		await evaluate(
			"document.querySelectorAll('#field-gallery [data-media-description] button[type=submit], #field-gallery [data-upload-descriptions]').length",
		),
		0,
		"with scripts, descriptions keep themselves in their rows without a Save button",
	);
	await evaluate(
		`for(const id of ${JSON.stringify(enhancedIds)}){const control=document.querySelector('[name="description_'+id+'__alternativeText__ca"]');control.value='Enhanced upload description';control.dispatchEvent(new Event('input',{bubbles:true}))}`,
	);
	await ready(
		`document.querySelector('#describe-${enhancedIds[1]} [data-card-status]').textContent.startsWith('Saved at ')`,
	);
	assert.equal(
		await evaluate("document.querySelector('[name=title__ca]').value"),
		"Unsaved parent title",
	);
	assert.equal(
		await evaluate(
			"document.querySelector('[data-editorial-form] [name=_revision]').value",
		),
		revision,
	);
	assert.equal(
		await evaluate(
			`fetch('/media/descriptions?ids=${enhancedIds.join(",")}',{headers:{Accept:'application/json'}}).then(r=>r.json()).then(v=>v.items.every(i=>i.text.translations.some(t=>t.alternativeText==='Enhanced upload description')))`,
		),
		true,
	);
	execFileSync(
		"php",
		[
			"tools/conventional-media-worker.php",
			`--config=${process.env.CMS_BROWSER_WORKER_CONFIG}`,
			"--max-jobs=10",
			"--max-seconds=60",
			"--worker-id=description-browser",
		],
		{ stdio: "pipe", timeout: 65000 },
	);
	// The field's rows show the real thumbnails; the cards below them repeat no picture or name.
	await ready(
		`(()=>{const images=${JSON.stringify(enhancedIds)}.map(id=>document.querySelector('#field-gallery .admin-selection:has(input[value="'+id+'"]) img.admin-thumbnail'));return images.every(i=>i && i.complete && i.naturalWidth>0)})()`,
		20000,
	);
	assert.deepEqual(
		await evaluate(
			"[...document.querySelectorAll('#field-gallery li > [data-media-description]')].map(c=>[!!c.querySelector('.admin-thumbnail'),c.querySelector('legend').classList.contains('admin-visually-hidden'),c.querySelector('legend').textContent.length>0])",
		),
		[
			[false, true, true],
			[false, true, true],
		],
		"each card keeps its image's name for screen readers only",
	);
	await ready(
		"document.querySelector('[data-save-status]').textContent.startsWith('Saved at ')",
	);
	await describeLater(enhancedIds[0]);
	assert.equal(
		await evaluate(
			`(async()=>{const form=document.querySelector('[data-editorial-form]');const body=new URLSearchParams(${JSON.stringify(originalRecord)});for(const name of ['_revision','_edit_sequence','_csrf'])body.set(name,form.elements.namedItem(name).value);return (await fetch(location.pathname,{method:'POST',body})).status})()`,
		),
		200,
		"restore the parent's kept edits before later journeys",
	);
	assert.equal(
		await evaluate("document.documentElement.scrollWidth<=innerWidth"),
		true,
	);
	// Restore shared fictional media so later publication journeys see the unchanged descriptions.
	await evaluate(
		`(async()=>{const originals=${JSON.stringify(originals)};const current=await fetch('/media/descriptions?ids=${ids.join(",")}',{headers:{Accept:'application/json'}}).then(r=>r.json());const body=new URLSearchParams({_csrf:document.querySelector('[name=_csrf]').value,_descriptions_end:'1'});for(const item of originals){body.append('media_ids[]',item.id);const prefix='description_'+item.id+'__';body.set(prefix+'revision',current.items.find(i=>i.id===item.id).revision);if(item.text.decorative)body.set(prefix+'decorative','1');for(const translation of item.text.translations)for(const field of ['alternativeText','caption','credit'])body.set(prefix+field+'__'+translation.locale,translation[field]);}const response=await fetch('/media/descriptions',{method:'POST',headers:{Accept:'application/json'},body});if(!response.ok)throw new Error('Restore fictional descriptions failed')})()`,
	);
	const previousLanguage = await evaluate(
		"document.querySelector('#admin-language').value",
	);
	await evaluate(
		"fetch('/settings/language',{method:'POST',body:new URLSearchParams({_csrf:document.querySelector('[name=_csrf]').value,language:'de',_return:'/media'})}).then(r=>{if(!r.ok)throw new Error('Language change failed')})",
	);
	await command("Emulation.setScriptExecutionDisabled", { value: true });
	await command("Emulation.setDeviceMetricsOverride", {
		width: 1440,
		height: 900,
		deviceScaleFactor: 1,
		mobile: false,
	});
	await navigate("/media", ".admin-media-grid");
	assert.equal(await evaluate("document.documentElement.lang"), "de");
	assert.equal(
		await evaluate("document.documentElement.scrollWidth<=innerWidth"),
		true,
		"German library labels wrap long uploaded filenames",
	);
	await command("Emulation.setDeviceMetricsOverride", {
		width: 360,
		height: 800,
		deviceScaleFactor: 1,
		mobile: false,
	});
	assert.equal(
		await evaluate("document.documentElement.scrollWidth<=innerWidth"),
		true,
		"German library also fits a narrow screen without scripts",
	);
	await evaluate(
		`fetch('/settings/language',{method:'POST',body:new URLSearchParams({_csrf:document.querySelector('[name=_csrf]').value,language:${JSON.stringify(previousLanguage)},_return:'/media'})}).then(r=>{if(!r.ok)throw new Error('Language restoration failed')})`,
	);
	assert.deepEqual(browserErrors, []);
	console.log(
		"PASS image descriptions: native multi-upload and bulk edits, missing alternatives, decoration, overlong text, concurrent library edits, descriptions in their rows remain separate from kept records, a later visit described in place, the way back from an image page also once saved and never elsewhere, real thumbnails and 360px layout.",
	);
} finally {
	await command("Emulation.setScriptExecutionDisabled", { value: false });
	await browser.close();
}
