import assert from "node:assert/strict";
import test from "node:test";

import {
	chooseLibraryOwner,
	recordFor,
	showPreparation,
	uploadFileMaximum,
	uploadThenProcessBatch,
	wakePreparation,
	watchPreparation,
} from "../../engine/src/cms/conventional/client/resumable-upload.js";

test("upload preflight selects the server image or video ceiling before creating a session", () => {
	const limits = { imageMaxBytes: "41943040", videoMaxBytes: "268435456" };
	assert.equal(
		uploadFileMaximum({ name: "trailer.mp4", type: "video/mp4" }, limits),
		268435456,
	);
	assert.equal(
		uploadFileMaximum({ name: "TRAILER.WEBM", type: "" }, limits),
		268435456,
	);
	assert.equal(
		uploadFileMaximum({ name: "poster.jpg", type: "image/jpeg" }, limits),
		41943040,
	);
	assert.equal(
		uploadFileMaximum({ name: "poster.mp4", type: "image/jpeg" }, limits),
		41943040,
	);
	assert.equal(
		uploadFileMaximum(
			{ name: "trailer.mp4", type: "video/mp4" },
			{ ...limits, videoMaxBytes: "41943040" },
		),
		41943040,
	);
});

test("conventional image batches queue every upload before waiting for derivatives", async () => {
	const calls = [];
	const files = [{ name: "one.jpg" }, { name: "two.jpg" }, { name: "three.jpg" }];
	const result = await uploadThenProcessBatch({
		files,
		async upload(file) {
			calls.push(`upload:${file.name}`);
			return { job: { id: `job-${file.name}` } };
		},
		async wait(jobId) {
			calls.push(`wait:${jobId}`);
			return true;
		},
	});

	assert.deepEqual(calls, [
		"upload:one.jpg",
		"upload:two.jpg",
		"upload:three.jpg",
		"wait:job-one.jpg",
		"wait:job-two.jpg",
		"wait:job-three.jpg",
	]);
	assert.deepEqual(result, {
		queuedCount: 3,
		readyCount: 3,
		everyDerivativeReady: true,
	});
});

test("conventional image batches do not start derivative waits after an upload failure", async () => {
	const calls = [];
	const completedUploads = [];
	await assert.rejects(
		uploadThenProcessBatch({
			files: [{ name: "one.jpg" }, { name: "broken.jpg" }, { name: "three.jpg" }],
			async upload(file) {
				calls.push(`upload:${file.name}`);
				if (file.name === "broken.jpg") throw new Error("upload failed");
				return {
					job: { id: `job-${file.name}` },
					upload: { id: `upload-${file.name}` },
				};
			},
			onQueued: ({ completed }) => completedUploads.push(completed.upload.id),
			async wait(jobId) {
				calls.push(`wait:${jobId}`);
				return true;
			},
		}),
		/upload failed/,
	);

	assert.deepEqual(calls, ["upload:one.jpg", "upload:broken.jpg"]);
	assert.deepEqual(
		completedUploads,
		["upload-one.jpg"],
		"partial failure retains completed receipts in upload order",
	);
});

function waitingRow(id) {
	const events = [];
	const state = {
		textContent: "Being prepared.",
		className: "admin-meta",
		removed: false,
		remove() {
			this.removed = true;
		},
	};
	const thumbnail = {
		textContent: "…",
		replacement: null,
		replaceWith(node) {
			this.replacement = node;
		},
	};
	const input = {
		dispatchEvent(event) {
			events.push(event);
		},
	};
	const row = {
		dataset: { mediaPending: id },
		ownerDocument: {
			createElement: (tag) => ({ tag }),
			defaultView: {
				Event: class {
					constructor(type, init) {
						this.type = type;
						this.bubbles = init.bubbles;
					}
				},
			},
		},
		querySelector(selector) {
			return (
				{
					"[data-media-state]": state.removed ? null : state,
					".admin-thumbnail": thumbnail,
					"input[type=hidden]": input,
				}[selector] ?? null
			);
		},
	};
	return { row, state, thumbnail, events };
}

test("rows of images being prepared update themselves until each is ready or failed", async () => {
	const first = waitingRow("a".repeat(32));
	const second = waitingRow("b".repeat(32));
	const root = {
		querySelectorAll: () =>
			[first, second].filter((r) => r.row.dataset.mediaPending).map((r) => r.row),
	};
	const timers = [];
	const requests = [];
	const answers = [
		{
			poll: 15,
			items: [
				{
					id: "a".repeat(32),
					state: "ready",
					text: null,
					thumbnail: "/media/a/thumbnail",
				},
				{
					id: "b".repeat(32),
					state: "preparing",
					text: "Being prepared. Ready in about 4 minutes.",
					thumbnail: null,
				},
			],
		},
		{
			poll: 15,
			items: [
				{
					id: "b".repeat(32),
					state: "failed",
					text: "This file could not be prepared. Upload it again.",
					thumbnail: null,
				},
			],
		},
	];
	watchPreparation(root, {
		request: async (url) => {
			requests.push(url);
			return { ok: true, json: async () => answers.shift() };
		},
		schedule: (callback, delay) => timers.push({ callback, delay }),
	});
	assert.equal(timers.length, 1);
	assert.equal(timers[0].delay, 3000, "the first check comes after a short wait");
	await timers[0].callback();
	assert.equal(requests[0], `/media/status?ids=${"a".repeat(32)},${"b".repeat(32)}`);
	assert.equal(first.thumbnail.replacement.src, "/media/a/thumbnail");
	assert.equal(first.state.removed, true, "a ready image carries no state word");
	assert.deepEqual(
		first.events.map((event) => [event.type, event.bubbles]),
		[["change", true]],
		"the ready image is offered to record keeping",
	);
	assert.equal(second.state.textContent, "Being prepared. Ready in about 4 minutes.");
	assert.equal(timers[1].delay, 15000, "the server sets how often to ask");
	await timers[1].callback();
	assert.equal(requests[1], `/media/status?ids=${"b".repeat(32)}`);
	assert.equal(second.state.className, "admin-field__error");
	assert.equal(second.thumbnail.textContent, "!");
	assert.equal(second.events.length, 0, "a failed image is never kept");
	assert.equal(timers.length, 2, "nothing is left to ask about");
});

test("asking for preparation is one authorized request that survives leaving the page", async () => {
	const calls = [];
	const accepted = await wakePreparation("token", async (url, options) => {
		calls.push([url, options]);
		return { ok: true };
	});
	assert.deepEqual(
		accepted,
		{ prepared: 0, remaining: 0 },
		"an answer without counts asks for nothing more",
	);
	assert.deepEqual(calls, [
		[
			"/api/jobs/wake",
			{
				method: "POST",
				headers: { Accept: "application/json", "X-CSRF-Token": "token" },
				keepalive: true,
			},
		],
	]);
	assert.equal(
		await wakePreparation("token", async () => ({ ok: false })),
		null,
		"a refusal leaves the files to the scheduled worker",
	);
	assert.equal(
		await wakePreparation("token", async () => {
			throw new TypeError("Failed to fetch");
		}),
		null,
		"so does a dropped connection",
	);
});

test("rows on a host that prepares only when asked ask first, until it fails or two minutes pass", async () => {
	const row = waitingRow("c".repeat(32));
	const root = {
		querySelectorAll: () => (row.row.dataset.mediaPending ? [row.row] : []),
	};
	const timers = [];
	const order = [];
	let clock = 0;
	const wakes = [{ prepared: 1, remaining: 0 }, { prepared: 0, remaining: 0 }, null];
	const preparing = {
		poll: 3,
		items: [
			{
				id: "c".repeat(32),
				state: "preparing",
				text: "Being prepared. Ready in a moment.",
				thumbnail: null,
			},
		],
	};
	watchPreparation(root, {
		request: async () => {
			order.push("status");
			return { ok: true, json: async () => preparing };
		},
		schedule: (callback, delay) => timers.push({ callback, delay }),
		wake: async () => {
			order.push("wake");
			return wakes.shift();
		},
		now: () => clock,
	});
	assert.equal(timers[0].delay, 0, "the first request for preparation goes at once");
	await timers[0].callback();
	assert.deepEqual(
		order,
		["wake", "status"],
		"preparation is asked for before the state",
	);
	assert.equal(timers[1].delay, 3000);
	await timers[1].callback();
	await timers[2].callback();
	assert.deepEqual(
		order,
		["wake", "status", "wake", "status", "wake", "status"],
		"each check asks again while the server accepts",
	);
	await timers[3].callback();
	assert.deepEqual(order.slice(6), ["status"], "a refused request is not repeated");

	const later = waitingRow("d".repeat(32));
	const laterOrder = [];
	const laterTimers = [];
	clock = 0;
	watchPreparation(
		{ querySelectorAll: () => [later.row] },
		{
			request: async () => {
				laterOrder.push("status");
				return { ok: true, json: async () => ({ poll: 3, items: [] }) };
			},
			schedule: (callback, delay) => laterTimers.push({ callback, delay }),
			wake: async () => {
				laterOrder.push("wake");
				return { prepared: 0, remaining: 0 };
			},
			now: () => clock,
		},
	);
	await laterTimers[0].callback();
	clock = 120000;
	await laterTimers[1].callback();
	assert.deepEqual(
		laterOrder,
		["wake", "status", "status"],
		"after two minutes the scheduled worker's estimate applies and the page stops asking",
	);
});

test("a page without a wake marker never asks for preparation", () => {
	const row = waitingRow("e".repeat(32));
	const timers = [];
	watchPreparation(
		{ querySelectorAll: () => [row.row], querySelector: () => null },
		{ schedule: (callback, delay) => timers.push({ callback, delay }) },
	);
	assert.equal(timers[0].delay, 3000, "it only asks where files stand");
});

test("a wake answers how many jobs it prepared and how many remain", async () => {
	assert.deepEqual(
		await wakePreparation("token", async () => ({
			ok: true,
			json: async () => ({ accepted: true, prepared: 4, remaining: 2 }),
		})),
		{ prepared: 4, remaining: 2 },
	);
	assert.deepEqual(
		await wakePreparation("token", async () => ({
			ok: true,
			json: async () => {
				throw new SyntaxError("Unexpected end of JSON input");
			},
		})),
		{ prepared: 0, remaining: 0 },
		"an unreadable answer asks for nothing more",
	);
});

function uploadStorage(value) {
	const items = new Map(
		value === undefined ? [] : [["utsuri-portable-cms:media-uploaded", String(value)]],
	);
	return {
		items,
		getItem: (key) => items.get(key) ?? null,
		setItem: (key, item) => items.set(key, item),
		removeItem: (key) => items.delete(key),
	};
}

test("after an upload the page asks until no media work remains, not only until its files are ready", async () => {
	const timers = [];
	const order = [];
	const answers = [
		{ prepared: 4, remaining: 3 },
		{ prepared: 0, remaining: 1 },
		{ prepared: 1, remaining: 0 },
	];
	const storage = uploadStorage(1000);
	watchPreparation(
		{ querySelectorAll: () => [] },
		{
			request: async () => {
				order.push("status");
				return { ok: true, json: async () => ({ poll: 3, items: [] }) };
			},
			schedule: (callback, delay) => timers.push({ callback, delay }),
			wake: async () => {
				order.push("wake");
				return answers.shift();
			},
			now: () => 5000,
			storage,
		},
	);
	assert.equal(timers[0]?.delay, 0, "a page loaded after an upload asks at once");
	await timers[0].callback();
	assert.equal(
		timers[1].delay,
		0,
		"a request that prepared work asks again at once for what remains",
	);
	await timers[1].callback();
	assert.equal(
		timers[2].delay,
		3000,
		"work another request is preparing is asked about after a pause",
	);
	await timers[2].callback();
	assert.deepEqual(
		order,
		["wake", "wake", "wake"],
		"ready files need no status requests",
	);
	assert.equal(timers.length, 3, "nothing remains, so the page stops asking");
	assert.equal(storage.items.size, 0, "and the upload is forgotten");
});

test("the page stops asking after an upload when a request fails or two minutes pass", async () => {
	const failing = [];
	const storage = uploadStorage(1000);
	watchPreparation(
		{ querySelectorAll: () => [] },
		{
			schedule: (callback, delay) => failing.push({ callback, delay }),
			wake: async () => null,
			now: () => 2000,
			storage,
		},
	);
	await failing[0].callback();
	assert.equal(failing.length, 1, "a refused or dropped request is not repeated");
	assert.equal(storage.items.size, 0, "and the scheduled worker prepares the rest");

	const late = [];
	let clock = 1000 + 119000;
	const lateWakes = [];
	watchPreparation(
		{ querySelectorAll: () => [] },
		{
			schedule: (callback, delay) => late.push({ callback, delay }),
			wake: async () => {
				lateWakes.push(clock);
				return { prepared: 4, remaining: 5 };
			},
			now: () => clock,
			storage: uploadStorage(1000),
		},
	);
	await late[0].callback();
	clock += 2000;
	await late[1].callback();
	assert.deepEqual(
		lateWakes,
		[120000],
		"two minutes after the upload the page stops asking",
	);
	assert.equal(late.length, 2);

	const old = [];
	watchPreparation(
		{ querySelectorAll: () => [] },
		{
			schedule: (callback, delay) => old.push({ callback, delay }),
			wake: async () => ({ prepared: 0, remaining: 1 }),
			now: () => 1000 + 120000,
			storage: uploadStorage(1000),
		},
	);
	assert.equal(old.length, 0, "an older upload starts nothing");

	const unmarked = [];
	watchPreparation(
		{ querySelectorAll: () => [], querySelector: () => null },
		{
			schedule: (callback, delay) => unmarked.push({ callback, delay }),
			now: () => 2000,
			storage: uploadStorage(1000),
		},
	);
	assert.equal(unmarked.length, 0, "a page whose host prepares on schedule never asks");
});

test("a new record is kept once before its first upload, and an existing one is not asked", async () => {
	const owner = new EventTarget();
	const panel = { dataset: { recordId: "" } };
	let asked = 0;
	owner.addEventListener("record-needed", (event) => {
		asked++;
		event.detail.wait.push(
			Promise.resolve().then(() => {
				panel.dataset.recordId = "a".repeat(32);
			}),
		);
	});
	assert.equal(await recordFor(panel, owner), true);
	assert.equal(await recordFor(panel, owner), true);
	assert.equal(asked, 1, "the record is asked for once");
	const lost = { dataset: { recordId: "" } };
	const failing = new EventTarget();
	failing.addEventListener("record-needed", (event) =>
		event.detail.wait.push(Promise.reject(new Error("offline"))),
	);
	assert.equal(await recordFor(lost, failing), false, "no record, no upload");
	assert.equal(
		await recordFor(lost, new EventTarget()),
		false,
		"nobody keeps it: no upload",
	);
});

test("the Mediateca sends each upload to the owner chosen under Belongs to, with that owner's video allowance", () => {
	const options = {
		website: { value: "website", dataset: { videoMaxBytes: "41943040" } },
		film: {
			value: `project/${"c".repeat(32)}/4`,
			dataset: { videoMaxBytes: "10485760" },
		},
	};
	const select = { selectedOptions: [options.website] };
	const panel = {
		dataset: { recordType: "", recordId: "", recordRevision: "", videoMaxBytes: "0" },
		querySelector: (selector) =>
			selector === "[data-media-upload-owner]" ? select : null,
	};
	chooseLibraryOwner(panel);
	assert.deepEqual(
		{ ...panel.dataset },
		{ recordType: "", recordId: "", recordRevision: "", videoMaxBytes: "41943040" },
		"the website names no record",
	);
	select.selectedOptions = [options.film];
	chooseLibraryOwner(panel);
	assert.deepEqual(
		{ ...panel.dataset },
		{
			recordType: "project",
			recordId: "c".repeat(32),
			recordRevision: "4",
			videoMaxBytes: "10485760",
		},
		"an entry names its type, identity and revision",
	);
});

test("a library card of a ready video shows the play sign until it has a frame, and how long it lasts", () => {
	const made = [];
	const document = {
		createElement: (tag) => {
			const node = {
				tag,
				className: "",
				textContent: "",
				children: [],
				append(...nodes) {
					this.children.push(...nodes);
				},
			};
			made.push(node);
			return node;
		},
		defaultView: { Event: class {} },
	};
	const thumbnail = {
		textContent: "…",
		className: "admin-thumbnail admin-thumbnail--pending",
		replacement: null,
		replaceWith(node) {
			this.replacement = node;
		},
	};
	const events = [];
	const card = {
		dataset: { mediaPending: "e".repeat(32), mediaKind: "video", mediaCard: "pending" },
		ownerDocument: document,
		querySelector: (selector) => (selector === ".admin-thumbnail" ? thumbnail : null),
		dispatchEvent: (event) => events.push(event),
	};
	showPreparation(card, {
		id: "e".repeat(32),
		state: "ready",
		text: null,
		thumbnail: null,
		kind: "Video",
		duration: "0:04",
	});
	assert.equal(card.dataset.mediaCard, "ready");
	assert.equal(card.dataset.mediaPending, undefined, "a ready card asks no more");
	assert.equal(thumbnail.textContent, "▶");
	assert.equal(thumbnail.className, "admin-thumbnail admin-video-thumbnail");
	const picture = thumbnail.replacement;
	assert.equal(picture.className, "admin-media-card__picture");
	const duration = picture.children[1];
	assert.equal(duration.className, "admin-media-card__duration");
	assert.deepEqual(
		[duration.children[0].textContent, duration.children[1]],
		["Video, ", "0:04"],
		"the length is read with what it is",
	);
	assert.equal(events.length, 1, "the ready card says so to the page");
});
