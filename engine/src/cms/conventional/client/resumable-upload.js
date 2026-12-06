import { mountMediaDescriptions } from "./media-descriptions.js";
import { messages } from "./messages.js";
import { inspectVideo, videoLimitProblem } from "./video-previews.js";

const STORAGE_PREFIX = "utsuri-portable-cms:media-upload:";
const JOB_POLL_ATTEMPTS = 90;
/** As long as the server's estimate expects a page to ask for preparation (MediaPreparation::WAKE_SECONDS). */
const WAKE_MILLISECONDS = 120000;
/** When this tab last uploaded, so the page that follows keeps asking until no media work remains. */
const UPLOADED_KEY = "utsuri-portable-cms:media-uploaded";

function isVideo(file) {
	return (
		file.type.startsWith("video/") || (!file.type && /\.(mp4|webm)$/i.test(file.name))
	);
}

export function uploadFileMaximum(file, limits) {
	return Number(isVideo(file) ? limits.videoMaxBytes : limits.imageMaxBytes);
}

/** A file resumes with the same owner it started with: a record, or the website when none is named. */
function storageKey(recordId, file) {
	return `${STORAGE_PREFIX}${recordId || "website"}:${file.name}:${file.size}:${file.lastModified}`;
}

async function json(response, fallback) {
	const value = await response.json();
	if (!response.ok) {
		throw new Error(value.message || fallback);
	}
	return value;
}

function delay(milliseconds) {
	return new Promise((resolve) => setTimeout(resolve, milliseconds));
}

async function waitForJob(jobId, onStatus, attention) {
	for (let attempt = 0; attempt < JOB_POLL_ATTEMPTS; attempt += 1) {
		let response;
		try {
			response = await fetch(`/api/jobs/${encodeURIComponent(jobId)}`, {
				headers: { Accept: "application/json" },
			});
		} catch {
			return false;
		}
		if (!response.ok) return false;
		const value = await response.json();
		const job = value.job;
		onStatus(job.status);
		if (job.status === "completed" && job.mediaStatus === "ready") return true;
		if (job.status === "needs_attention") {
			throw new Error(attention);
		}
		await delay(1000);
	}
	return false;
}

async function uploadFile(panel, file, onProgress) {
	const recordType = panel.dataset.recordType;
	const recordId = panel.dataset.recordId;
	const revision = Number(panel.dataset.recordRevision);
	const csrf = panel.dataset.csrfToken;
	const key = storageKey(recordId, file);
	const clientUploadId = sessionStorage.getItem(key) || crypto.randomUUID();
	sessionStorage.setItem(key, clientUploadId);
	const commonHeaders = { "X-CSRF-Token": csrf };
	const incomplete = messages(panel)("upload.incomplete");
	const read = (response) => json(response, incomplete);
	// The website's own upload names no record and expects no revision.
	const created = await read(
		await fetch(
			recordId
				? `/api/records/${encodeURIComponent(recordType)}/${encodeURIComponent(recordId)}/media-uploads`
				: "/api/media-uploads",
			{
				method: "POST",
				headers: { ...commonHeaders, "Content-Type": "application/json" },
				body: JSON.stringify({
					formatVersion: 1,
					...(recordId ? { expectedRevision: revision } : {}),
					filename: file.name,
					declaredType:
						file.type ||
						(/\.mp4$/i.test(file.name)
							? "video/mp4"
							: /\.webm$/i.test(file.name)
								? "video/webm"
								: ""),
					byteSize: file.size,
					clientUploadId,
				}),
			},
		),
	);
	let upload = created.upload;
	sessionStorage.setItem(`${key}:accepted`, upload.id);
	const completed = new Set(upload.completedParts.map((part) => part.partNumber));
	let uploadedBytes = upload.completedParts.reduce(
		(total, part) => total + part.byteSize,
		0,
	);
	onProgress(uploadedBytes, file.size);
	for (let partNumber = 1; partNumber <= upload.partCount; partNumber += 1) {
		if (completed.has(partNumber)) continue;
		const start = (partNumber - 1) * upload.partSize;
		const part = file.slice(
			start,
			Math.min(file.size, start + upload.partSize),
			file.type,
		);
		const value = await read(
			await fetch(
				`/api/media-uploads/${encodeURIComponent(upload.id)}/parts/${partNumber}`,
				{
					method: "PUT",
					headers: commonHeaders,
					body: part,
				},
			),
		);
		upload = value.upload;
		uploadedBytes += part.size;
		onProgress(uploadedBytes, file.size);
	}
	const completedValue = await read(
		await fetch(`/api/media-uploads/${encodeURIComponent(upload.id)}/complete`, {
			method: "POST",
			headers: commonHeaders,
		}),
	);
	// A replay after a partial field batch must name the same completed image.
	if (!panel.dataset.uploadField) {
		sessionStorage.removeItem(key);
		sessionStorage.removeItem(`${key}:accepted`);
	}
	return completedValue;
}

export async function uploadThenProcessBatch({
	files,
	upload,
	wait,
	onUploading = () => {},
	onQueued = () => {},
	onProcessing = () => {},
}) {
	const queued = [];
	for (let index = 0; index < files.length; index += 1) {
		const file = files[index];
		onUploading({ file, index, total: files.length });
		const completed = await upload(file, index);
		queued.push({ file, jobId: completed.job.id });
		onQueued({
			file,
			index,
			total: files.length,
			queuedCount: queued.length,
			completed,
		});
	}

	let readyCount = 0;
	const readiness = await Promise.all(
		queued.map(async ({ file, jobId }, index) => {
			const ready = await wait(jobId, (jobStatus) => {
				onProcessing({
					file,
					index,
					total: files.length,
					readyCount,
					jobStatus,
				});
			});
			if (ready) readyCount += 1;
			onProcessing({
				file,
				index,
				total: files.length,
				readyCount,
				jobStatus: ready ? "completed" : "queued",
			});
			return ready;
		}),
	);

	return {
		queuedCount: queued.length,
		readyCount,
		everyDerivativeReady: readiness.every(Boolean),
	};
}

/** Reuse the native form round trip so PHP applies field limits to the latest unsaved values. */
export function submitUploadSelection(panel, sessions, failed = false) {
	const form = panel.closest("[data-editorial-form]");
	if (!panel.dataset.uploadField || !form || sessions.length === 0) return false;
	const document = panel.ownerDocument;
	for (const id of sessions) {
		const input = document.createElement("input");
		input.type = "hidden";
		input.name = "_completed_uploads[]";
		input.value = id;
		form.append(input);
	}
	if (failed) {
		const input = document.createElement("input");
		input.type = "hidden";
		input.name = "_upload_failed";
		input.value = "1";
		form.append(input);
	}
	const submitter = document.createElement("button");
	submitter.type = "submit";
	submitter.name = "_editor_action";
	submitter.value = `uploaded-media:${panel.dataset.uploadField}`;
	submitter.formNoValidate = true;
	submitter.hidden = true;
	form.append(submitter);
	form.requestSubmit(submitter);
	return true;
}

/** One row per chosen file in the field's list, with its own progress, until the field takes the files. */
function uploadRows(panel, files) {
	const list = panel
		.closest("[data-reference-control], [data-video-reference]")
		?.querySelector(".admin-selections, .admin-video-rows");
	if (!list) return null;
	const document = panel.ownerDocument;
	const video = list.classList.contains("admin-video-rows");
	for (const row of list.querySelectorAll("[data-upload-row]")) row.remove();
	return files.map((file) => {
		const row = document.createElement("li");
		row.className = video ? "admin-video-row" : "admin-selection";
		row.dataset.uploadRow = "";
		const thumbnail = document.createElement("span");
		thumbnail.className = "admin-thumbnail admin-thumbnail--pending";
		thumbnail.setAttribute("aria-hidden", "true");
		thumbnail.textContent = "…";
		const text = document.createElement("span");
		if (video) text.className = "admin-video-row__text";
		text.textContent = file.name;
		const progress = document.createElement("progress");
		progress.className = "admin-progress";
		progress.max = 1;
		progress.value = 0;
		progress.setAttribute("aria-label", file.name);
		text.append(progress);
		row.append(thumbnail, text);
		list.append(row);
		return { row, text, progress, thumbnail };
	});
}

/**
 * In the Mediateca each chosen file is a card at the top of the grid with its own progress, as a
 * field shows rows; null where the page lists something else (a search, a filter, a later page).
 */
export function uploadCards(panel, files) {
	const grid = panel.ownerDocument.querySelector("[data-media-upload-cards]");
	if (!grid) return null;
	const document = panel.ownerDocument;
	for (const card of grid.querySelectorAll("[data-upload-card]")) card.remove();
	const entries = files.map((file) => {
		const card = document.createElement("li");
		card.className = "admin-card admin-media-card";
		card.dataset.mediaCard = "pending";
		card.dataset.uploadCard = "";
		card.dataset.mediaKind = isVideo(file) ? "video" : "image";
		const link = document.createElement("a");
		const thumbnail = document.createElement("span");
		thumbnail.className = "admin-thumbnail admin-thumbnail--pending";
		thumbnail.setAttribute("aria-hidden", "true");
		thumbnail.textContent = "…";
		const name = document.createElement("strong");
		name.textContent = file.name;
		link.append(thumbnail, name);
		const progress = document.createElement("progress");
		progress.className = "admin-progress";
		progress.max = 1;
		progress.value = 0;
		progress.setAttribute("aria-label", file.name);
		card.append(link, progress);
		return { row: card, text: card, progress, thumbnail, link };
	});
	// Newest first, as the library lists them once the page is drawn again.
	grid.prepend(...entries.map((entry) => entry.row).reverse());
	grid.hidden = false;
	// An empty library says so beside the grid; the first card ends that.
	const empty = grid.nextElementSibling;
	if (empty?.classList.contains("admin-empty")) empty.hidden = true;
	return entries;
}

/** An uploaded file's card leads to its page and says it is being prepared, until the page learns more. */
export function settleUploadCard(entry, media, text) {
	entry.progress.remove();
	entry.link.href = `/media/${media.id}`;
	entry.row.dataset.mediaId = media.id;
	entry.row.dataset.mediaPending = media.id;
	const state = entry.row.ownerDocument.createElement("p");
	state.className = "admin-meta";
	state.setAttribute("role", "status");
	state.dataset.mediaState = "";
	state.textContent = text;
	entry.row.append(state);
}

function failUploadRow(entry, message) {
	entry.progress.remove();
	entry.thumbnail.textContent = "!";
	entry.row.dataset.mediaCard &&= "failed";
	const note = entry.row.ownerDocument.createElement("small");
	note.className = "admin-field__error";
	note.textContent = message;
	entry.text.append(note);
}

/** A waiting row takes the state the server reports: still preparing, ready or failed. */
export function showPreparation(row, item) {
	const state = row.querySelector("[data-media-state]");
	if (item.state === "preparing") {
		if (state && item.text) state.textContent = item.text;
		return;
	}
	delete row.dataset.mediaPending;
	const thumbnail = row.querySelector(".admin-thumbnail");
	if (item.state === "failed") {
		if (state) {
			state.textContent = item.text;
			state.className = "admin-field__error";
		}
		if (thumbnail) thumbnail.textContent = "!";
		row.dataset.mediaCard &&= "failed";
		// A file that could not be prepared needs no description.
		for (const node of row.parentElement
			?.closest("[data-reference-control]")
			?.querySelectorAll(
				`[data-media-description="${item.id}"], [data-description-warning="${item.id}"]`,
			) ?? [])
			node.hidden = true;
		return;
	}
	state?.remove();
	// Until now a missing description was a quiet hint; a ready image needs it before publishing.
	const describe = row.querySelector("[data-description-warning]");
	describe?.classList.replace("admin-meta", "admin-field__error");
	if (thumbnail && item.thumbnail) {
		const image = row.ownerDocument.createElement("img");
		image.className = "admin-thumbnail";
		image.src = item.thumbnail;
		image.width = 80;
		image.height = 64;
		image.alt = "";
		thumbnail.replaceWith(image);
	}
	if (item.thumbnail && row.dataset.videoRow === "poster") {
		// A video without a frame of its own shows its poster once the poster is ready.
		const frame = row.parentElement?.querySelector(
			'[data-video-row="video"] [data-video-frame-image][hidden]',
		);
		if (frame) {
			frame.src = item.thumbnail;
			frame.hidden = false;
			const fallback = frame.parentElement?.querySelector(
				"[data-video-frame-fallback]",
			);
			if (fallback) fallback.hidden = true;
		}
	}
	row.dataset.mediaCard &&= "ready";
	if (row.dataset.mediaKind === "video") {
		// A library card of a ready video shows its frame, or the play sign, and how long it lasts.
		const shown = row.querySelector(".admin-thumbnail");
		if (shown && !item.thumbnail) {
			// The play sign sits where the frame will be, as on a card the server draws.
			shown.className = "admin-thumbnail admin-video-thumbnail";
			shown.textContent = "▶";
		}
		if (shown && item.duration) {
			const document = row.ownerDocument;
			const picture = document.createElement("span");
			picture.className = "admin-media-card__picture";
			const duration = document.createElement("small");
			duration.className = "admin-media-card__duration";
			const kind = document.createElement("span");
			kind.className = "admin-visually-hidden";
			kind.textContent = `${item.kind ?? ""}, `;
			duration.append(kind, item.duration);
			shown.replaceWith(picture);
			picture.append(shown, duration);
		}
	}
	if (!item.thumbnail && thumbnail && row.dataset.videoRow === "video") {
		// A ready video without a frame of its own shows its poster, or the play sign.
		const poster = row.parentElement?.querySelector(
			'[data-video-row="poster"] img.admin-thumbnail',
		);
		if (poster) thumbnail.replaceWith(poster.cloneNode(true));
		else thumbnail.textContent = "▶";
	}
	// The ready file can now be kept with the record.
	const view = row.ownerDocument.defaultView ?? globalThis;
	(row.querySelector("input[type=hidden]") ?? row).dispatchEvent(
		new view.Event("change", { bubbles: true }),
	);
}

/**
 * Asks the server to prepare waiting media. A host that cannot prepare after its response answers
 * once it has, within its limits; one that can answers at once and prepares after. Resolves how
 * many jobs it prepared and how many remain, or null when it refused or the connection dropped:
 * the scheduled worker prepares the rest.
 */
export function wakePreparation(csrf, request = fetch) {
	return request("/api/jobs/wake", {
		method: "POST",
		headers: { Accept: "application/json", "X-CSRF-Token": csrf },
		// The request survives the page sending the form that keeps the uploaded files.
		keepalive: true,
	}).then(
		async (response) => {
			if (!response.ok) return null;
			let value = {};
			try {
				value = await response.json();
			} catch {
				/* An answer without counts leaves nothing more to ask for. */
			}
			const count = (number) => (Number.isInteger(number) && number > 0 ? number : 0);
			return { prepared: count(value?.prepared), remaining: count(value?.remaining) };
		},
		() => null,
	);
}

/** The page's way to ask for preparation, when its uploads need asking. */
function pageWake(root) {
	const panel = root.querySelector?.("[data-media-wake]");
	return panel ? () => wakePreparation(panel.dataset.csrfToken) : null;
}

/** Remembers an upload, or forgets it once nothing more is asked for; a private window may refuse either. */
function rememberUpload(time, storage = null) {
	try {
		const session = storage ?? globalThis.sessionStorage;
		if (time === null) session?.removeItem(UPLOADED_KEY);
		else session?.setItem(UPLOADED_KEY, String(time));
	} catch {
		/* The page then asks only while its own files are being prepared. */
	}
}

/** When this tab uploaded, if within the time pages ask for preparation. */
function recentUpload(time, storage = null) {
	try {
		const uploaded = Number(
			(storage ?? globalThis.sessionStorage)?.getItem(UPLOADED_KEY),
		);
		return uploaded > 0 && uploaded <= time && time - uploaded < WAKE_MILLISECONDS
			? uploaded
			: null;
	} catch {
		return null;
	}
}

/**
 * Rows of files still being prepared ask where they stand until each is ready or failed. Where the
 * server prepares when asked, the page asks before each check, and after an upload until no media
 * work remains (an image's extra widths come after the image), for two minutes and until a
 * request fails.
 */
export function watchPreparation(
	root,
	{
		request = (url) => fetch(url, { headers: { Accept: "application/json" } }),
		schedule = setTimeout,
		wake = pageWake(root),
		now = Date.now,
		storage = null,
	} = {},
) {
	const waiting = () => [...root.querySelectorAll("[data-media-pending]")];
	let poll = 3;
	const uploaded = wake === null ? null : recentUpload(now(), storage);
	const started = uploaded ?? now();
	let waking = wake !== null;
	let remaining = uploaded !== null;
	let prepared = false;
	const check = async () => {
		if (waiting().length === 0 && !remaining) return;
		// Ask for preparation before asking where files stand, until it fails or the server stops expecting it.
		if (waking) {
			const answer = now() - started < WAKE_MILLISECONDS ? await wake() : null;
			waking = answer !== null;
			remaining = waking && answer.remaining > 0;
			prepared = waking && answer.prepared > 0;
			if (!remaining) rememberUpload(null, storage);
		}
		const rows = waiting();
		const ids = [...new Set(rows.map((row) => row.dataset.mediaPending))];
		// One request asks about twelve files at most.
		for (let start = 0; start < ids.length; start += 12) {
			try {
				const response = await request(
					`/media/status?ids=${ids.slice(start, start + 12).join(",")}`,
				);
				if (!response.ok) continue;
				const value = await response.json();
				if (Number.isInteger(value.poll) && value.poll > 0) poll = value.poll;
				for (const item of value.items ?? [])
					for (const row of rows)
						if (row.dataset.mediaPending === item.id) showPreparation(row, item);
			} catch {
				/* The next check asks again. */
			}
		}
		const pending = waiting().length > 0;
		// A request that prepared work before answering asks again at once for what remains.
		if (pending || remaining) schedule(check, !pending && prepared ? 0 : poll * 1000);
	};
	if (waiting().length > 0 || remaining) schedule(check, waking ? 0 : poll * 1000);
	return check;
}

if (globalThis.document) watchPreparation(globalThis.document);

/**
 * A new record is kept before its first upload, so the files belong to it. The record keeper
 * keeps the page's values and tells each upload panel the record; false when it could not.
 */
export async function recordFor(panel, owner) {
	if (panel.dataset.recordId) return true;
	const wait = [];
	owner.dispatchEvent(new CustomEvent("record-needed", { detail: { wait } }));
	await Promise.allSettled(wait);
	return Boolean(panel.dataset.recordId);
}

/**
 * The Mediateca's upload sends to the owner chosen under "Belongs to": the website, or an entry
 * named as type/id/revision. Each owner has its own video allowance.
 */
export function chooseLibraryOwner(panel) {
	const select = panel.querySelector("[data-media-upload-owner]");
	const option = select?.selectedOptions?.[0];
	if (!option) return;
	const [type = "", id = "", revision = ""] =
		option.value === "website" ? [] : option.value.split("/");
	panel.dataset.recordType = type;
	panel.dataset.recordId = id;
	panel.dataset.recordRevision = revision;
	panel.dataset.videoMaxBytes = option.dataset.videoMaxBytes ?? "0";
}

/** The poster's file name: the video's own name with the poster's ending. */
function posterName(name) {
	return `${name.replace(/\.[a-z0-9]+$/i, "")}-poster.jpg`;
}

for (const panel of globalThis.document?.querySelectorAll("[data-media-upload]") ??
	[]) {
	const document = panel.ownerDocument;
	const input = panel.querySelector("[data-media-upload-files]");
	const button = panel.querySelector("[data-media-upload-start]");
	const progress = panel.querySelector("[data-media-upload-progress]");
	const status = panel.querySelector("[data-media-upload-status]");
	const nativeButton = panel.querySelector("[data-native-upload-start]");
	const owner = panel.closest("[data-editorial-form]") ?? panel;
	const library = panel.hasAttribute("data-library-upload");
	const t = messages(panel);
	// Only a library upload (a record's or the Mediateca's) has cards of its own; a field's images are described in their rows.
	const descriptions = mountMediaDescriptions(panel);
	if (library) {
		// The form's own submission becomes the resumable upload, which also says how far each file is.
		panel.addEventListener("submit", (event) => {
			event.preventDefault();
			button.click();
		});
		// An uploaded image's description card shows the image once its card is ready.
		document
			.querySelector("[data-media-upload-cards]")
			?.addEventListener("change", (event) => {
				const id = event.target?.dataset?.mediaId;
				if (id) descriptions.ready(id);
			});
	}
	if (nativeButton) nativeButton.hidden = true;
	const chooseButtons = [...panel.querySelectorAll("[data-media-upload-choose]")];
	const disclosure = panel.closest(".admin-picker__upload");
	const videoField =
		panel.dataset.uploadKind === "video"
			? panel.closest("[data-video-reference]")
			: null;
	let choose = chooseButtons[0] ?? null;
	let kind = "";
	if (choose && disclosure) {
		// One step: the field's button opens the file chooser and choosing starts the upload.
		// Each file shows as a row of the field with its progress; failures say what to do.
		if (videoField) {
			// A video field asks for what is missing: the video, then its poster image.
			videoField.querySelector(".admin-video-choosers")?.after(panel);
			disclosure.remove();
			for (const each of chooseButtons)
				videoField
					.querySelector(
						`[data-video-choosers="${each.dataset.mediaUploadChoose}"] .admin-picker__add`,
					)
					?.prepend(each);
		} else {
			disclosure.parentElement.after(panel);
			disclosure.replaceWith(choose);
		}
		panel.classList.add("admin-upload--direct");
		for (const each of chooseButtons) {
			each.hidden = false;
			each.addEventListener("click", () => {
				if (owner.hasAttribute("data-upload-busy")) return;
				choose = each;
				kind = each.dataset.mediaUploadChoose;
				if (videoField) {
					input.accept =
						kind === "video" ? panel.dataset.videoTypes : panel.dataset.imageTypes;
					input.multiple = false;
				}
				input.click();
			});
		}
		input.addEventListener("change", () => {
			if (input.files.length > 0) button.click();
		});
	} else if (button) button.hidden = false;
	const posterMissing = () =>
		videoField?.querySelector('[data-video-value="poster"]')?.value === "";
	const refuse = (message) => {
		owner.removeAttribute("data-upload-busy");
		status.classList.remove("admin-visually-hidden");
		// A refusal is a problem to fix, said where the upload button is.
		status.classList.toggle("admin-field__error", choose !== null);
		status.textContent = message;
		(choose ?? input).focus();
		if (choose) input.value = "";
	};
	button.addEventListener("click", async () => {
		if (owner.hasAttribute("data-upload-busy")) return;
		const files = [...input.files];
		if (files.length > 8) return refuse(t("upload.limit"));
		if (files.length === 0) return refuse(t("upload.select"));
		if (library) chooseLibraryOwner(panel);
		for (const file of files) {
			const maximum = uploadFileMaximum(file, panel.dataset);
			const accepted = sessionStorage.getItem(
				`${storageKey(panel.dataset.recordId, file)}:accepted`,
			);
			// An owner that takes no videos at all is explained by the server in its own words.
			if (!accepted && maximum > 0 && file.size > maximum)
				return refuse(
					t("upload.too_large", {
						name: file.name,
						limit: Math.round((maximum / 1048576) * 100) / 100,
					}),
				);
		}
		owner.setAttribute("data-upload-busy", "");
		const chosenVideo =
			videoField && kind === "video"
				? files.find((file) => file.type.startsWith("video/"))
				: null;
		if (chosenVideo) {
			// The browser measures what it can before uploading, and draws the first frame as the poster.
			const url = URL.createObjectURL(chosenVideo);
			let facts = null;
			try {
				facts = await inspectVideo(url, document);
			} finally {
				URL.revokeObjectURL(url);
			}
			const problem = facts
				? videoLimitProblem(facts, JSON.parse(panel.dataset.videoLimits || "{}"))
				: null;
			if (problem)
				return refuse(
					t(`video.limit_${problem.key}`, {
						actual: problem.actual,
						limit: problem.limit,
					}),
				);
			if (facts?.frame && posterMissing())
				files.push(
					new File([facts.frame], posterName(chosenVideo.name), {
						type: "image/jpeg",
					}),
				);
		}
		// Only now, with files that fit, does a new record get kept for them. The Mediateca names its owner.
		if (!library && !(await recordFor(panel, owner)))
			return refuse(t("upload.record_failed"));
		const starts = [
			...owner.querySelectorAll(
				"[data-media-upload-start], [data-media-upload-choose]",
			),
		];
		for (const start of starts) start.disabled = true;
		input.disabled = true;
		const rows = choose
			? uploadRows(panel, files)
			: library
				? uploadCards(panel, files)
				: null;
		// Cards ask the page where their files stand, as rows of a field do.
		const cards = library && rows !== null;
		let settled = 0;
		// The rows show progress; the status line still narrates it to assistive technology.
		status.classList.toggle("admin-visually-hidden", rows !== null);
		status.classList.remove("admin-field__error");
		if (!rows) {
			progress.hidden = false;
			progress.value = 0;
		}
		const sessions = [];
		try {
			const mediaByJob = new Map();
			const result = await uploadThenProcessBatch({
				files,
				upload: async (file, index) => {
					const completed = await uploadFile(panel, file, (uploaded, total) => {
						const value = total > 0 ? uploaded / total : 0;
						if (rows) rows[index].progress.value = value;
						else progress.value = value;
					});
					// The page that follows asks until no media work remains.
					if (panel.dataset.mediaWake) rememberUpload(Date.now());
					// A host that prepares when asked does it while the next file uploads; the other already does.
					if (panel.dataset.mediaWake === "in_request")
						void wakePreparation(panel.dataset.csrfToken);
					if (!panel.dataset.uploadField) await descriptions.add(completed.media);
					mediaByJob.set(completed.job.id, completed.media.id);
					return completed;
				},
				wait: async (jobId, onStatus) => {
					if (panel.dataset.uploadField || cards) return false;
					const ready = await waitForJob(
						jobId,
						onStatus,
						t("upload.derivative_attention"),
					);
					if (ready) descriptions.ready(mediaByJob.get(jobId));
					return ready;
				},
				onUploading: ({ file, index, total }) => {
					status.textContent = t("upload.uploading", {
						position: index + 1,
						total,
						name: file.name,
					});
				},
				onQueued: ({ index, queuedCount, total, completed }) => {
					if (panel.dataset.uploadField) sessions.push(completed.upload.id);
					if (cards)
						settleUploadCard(
							rows[index],
							completed.media,
							panel.dataset.pendingText ?? "",
						);
					settled += 1;
					status.textContent = t("upload.queued", { count: queuedCount, total });
				},
				onProcessing: ({ total, readyCount, jobStatus }) => {
					status.textContent =
						jobStatus === "retry"
							? t("upload.processing_retry", { ready: readyCount, total })
							: t("upload.processing", { ready: readyCount, total });
				},
			});
			progress.value = 1;
			status.textContent = result.everyDerivativeReady
				? t.plural("upload.prepared", files.length)
				: t.plural("upload.pending", files.length);
			input.value = "";
			// Without a round trip to a page that asks, this page asks for what remains; cards always ask.
			if (!submitUploadSelection(panel, sessions) && (panel.dataset.mediaWake || cards))
				watchPreparation(document);
		} catch (error) {
			// A dropped connection is a TypeError in the browser's own words; the server explains the rest.
			const reason =
				error instanceof Error && !(error instanceof TypeError)
					? error.message
					: t("upload.failed");
			status.textContent = rows ? `${reason} ${t("upload.again")}` : reason;
			// Files that did not finish say so in their own row; finished ones still join the field.
			for (const entry of rows?.slice(cards ? settled : sessions.length) ?? [])
				failUploadRow(entry, `${reason} ${t("upload.again")}`);
			if (cards && settled > 0) watchPreparation(document);
			submitUploadSelection(panel, sessions, true);
		} finally {
			owner.removeAttribute("data-upload-busy");
			for (const start of starts) start.disabled = false;
			input.disabled = false;
			if (choose) {
				input.value = "";
				// Without a round trip, the way to try again keeps the focus.
				if (sessions.length === 0) choose.focus();
			}
		}
	});
}
