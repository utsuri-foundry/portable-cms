import { descriptionState, reduceDescriptions } from "./media-descriptions-model.js";
import { messages } from "./messages.js";
import { createRecordKeeper } from "./record-keeper.js";

const PLACEHOLDER = "00000000000000000000000000000000";
const ID = /^[a-f0-9]{32}$/;
const REQUEST_TIMEOUT = 15000;
// The same 24-hour clock as the record's own "Saved at", whatever the interface language.
const CLOCK = { hour: "2-digit", minute: "2-digit", hourCycle: "h23" };

/**
 * Descriptions are media data: they keep themselves the way a record does, through their own
 * separate native form and endpoint, so record content never travels with them. Cards either
 * follow one another in the panel's own list (a record's library upload) or open in the row of
 * the image they describe (`open`), where a closed card is put away once it is kept.
 */
export function mountMediaDescriptions(
	panel,
	{
		fetcher = globalThis.fetch,
		schedule = globalThis.setTimeout,
		cancelTimer = globalThis.clearTimeout,
		now = () => new Date(),
		entries = (form) => [
			...new (form.ownerDocument.defaultView?.FormData ?? globalThis.FormData)(form),
		],
		onWarning = () => {},
	} = {},
) {
	const section = panel.querySelector("[data-upload-descriptions]");
	const template = panel.querySelector("[data-media-description-template]");
	const form = panel.ownerDocument.getElementById(
		section?.dataset.descriptionsForm || "media-descriptions-form",
	);
	if (!section || !template || !form)
		return {
			add: async () => {},
			open: async () => null,
			close: () => {},
			ready: () => {},
			dispose: () => {},
		};
	const document = panel.ownerDocument;
	const view = document.defaultView ?? null;
	const t = messages(section);
	const status = section.querySelector("[data-descriptions-status]");
	const cards = section.querySelector("[data-description-cards]");
	const button = section.querySelector("button[type=submit]");
	const controllers = new Map();
	const listeners = [];
	// Cards opened in a row, the row each was asked for, and those closed but not yet put away.
	const placed = new Map();
	const places = new Map();
	const closing = new Set();
	let state = descriptionState();
	state.ids = [...cards.querySelectorAll("[data-media-description]")].map(
		(card) => card.dataset.mediaDescription,
	);
	let sequence = 0;
	let savedAt = "";
	let refused = false;
	let needsContext = false;
	let lastCard = null;

	async function request(url, options = {}) {
		const controller = new AbortController();
		const timer = schedule(() => controller.abort(), REQUEST_TIMEOUT);
		controllers.set(controller, timer);
		try {
			const response = await fetcher(url, { ...options, signal: controller.signal });
			let value = null;
			try {
				value = await response.json();
			} catch {
				value = null;
			}
			return { response, value };
		} finally {
			cancelTimer(timer);
			controllers.delete(controller);
		}
	}
	function link(id = null) {
		const element = document.createElement("a");
		element.href = id === null ? "/media" : `/media/${id}`;
		element.target = "_blank";
		element.rel = "noopener";
		element.textContent = t(id === null ? "title" : "review");
		return element;
	}
	const cardOf = (id) =>
		placed.get(id) ?? cards.querySelector(`[data-media-description="${id}"]`);
	/** The edited cards' text; revisions join at send time, so a kept save reads as clean. */
	function values() {
		const body = new URLSearchParams();
		const fields = state.edited.length > 0 ? entries(form) : [];
		for (const id of state.edited) {
			const prefix = `description_${id}__`;
			body.append("media_ids[]", id);
			for (const [name, value] of fields)
				if (
					typeof value === "string" &&
					name.startsWith(prefix) &&
					name !== `${prefix}revision`
				)
					body.append(name, value);
		}
		return body.toString();
	}
	/** A session renewed in another tab gives this page a new form token, as the record does. */
	async function renewContext() {
		const record =
			panel.closest?.("[data-editorial-form]") ??
			document.querySelector?.("[data-editorial-form]");
		if (!record) return;
		const { response, value } = await request(`${record.action}?_keep_context=1`, {
			credentials: "same-origin",
			headers: { Accept: "application/json" },
		});
		if (!response.ok || typeof value?.csrf !== "string") throw Error(t("keep.sign_in"));
		for (const input of document.querySelectorAll('[name="_csrf"]'))
			input.value = value.csrf;
		for (const upload of document.querySelectorAll("[data-media-upload]"))
			upload.dataset.csrfToken = value.csrf;
		needsContext = false;
	}
	function holds(item, sent) {
		const prefix = `description_${item.id}__`;
		return (
			item.text?.decorative === sent.has(`${prefix}decorative`) &&
			item.text.translations.every((translation) =>
				["alternativeText", "caption", "credit"].every(
					(field) =>
						(sent.get(`${prefix}${field}__${translation.locale}`) ??
							translation[field]) === translation[field],
				),
			)
		);
	}
	async function write(body, _id, keepalive) {
		// Only this answer can say a card refused; a lost one is the connection's failure.
		refused = false;
		try {
			if (needsContext) await renewContext();
			const sent = new URLSearchParams(body);
			sent.set("_csrf", form.elements.namedItem("_csrf")?.value ?? "");
			sent.set("_descriptions_end", "1");
			for (const id of sent.getAll("media_ids[]"))
				sent.set(
					`description_${id}__revision`,
					cardOf(id)?.querySelector("[data-description-revision]")?.value ?? "0",
				);
			const { response, value } = await request(form.action, {
				method: "POST",
				credentials: "same-origin",
				// Browsers refuse a keepalive body over 64 KiB; a larger one goes as an ordinary request.
				keepalive: keepalive && sent.toString().length < 65536,
				headers: { Accept: "application/json" },
				body: sent,
			});
			if (
				[401, 403].includes(response.status) ||
				(response.redirected && new URL(response.url).pathname === "/login")
			) {
				needsContext = true;
				throw Error(t("keep.sign_in"));
			}
			if (!Array.isArray(value?.items)) {
				// A refused form names its reason; the next change tries again.
				if (response.status === 422 && typeof value?.message === "string")
					return { errors: { "": value.message }, items: [] };
				throw Error(t("keep.network"));
			}
			// A retry after a lost answer meets its own save as a conflict: the same text was kept.
			const items = value.items.map((item) =>
				item.error && holds(item, sent) ? { ...item, error: null } : item,
			);
			const errors = {};
			for (const item of items) if (item.error) errors[item.id] = item.error;
			return { errors, items };
		} catch (error) {
			throw Error(
				error.message === t("keep.sign_in") ? error.message : t("keep.network"),
			);
		}
	}
	/**
	 * One line per image says what it still needs: its row's, or its card's on its own. A row's
	 * control, which can hold its card open, follows the same news through `onWarning`.
	 */
	function describe(id, warning) {
		for (const node of document.querySelectorAll(
			`[data-description-warning="${id}"]`,
		)) {
			if (node.hasAttribute?.("aria-expanded")) continue;
			node.hidden = !warning;
			node.textContent = warning;
		}
		const own = cardOf(id)?.querySelector("[data-description-warning]");
		if (own) {
			own.hidden = !warning;
			own.textContent = warning;
		}
		onWarning(id, warning);
	}
	function kept(result) {
		savedAt = now().toLocaleTimeString(document.documentElement.lang || "en", CLOCK);
		for (const item of result.items) {
			const root = cardOf(item.id);
			if (!root) continue;
			root.querySelector("[data-description-revision]").value = String(item.revision);
			// A refusal reads like a field error in its own card; a kept card says nothing.
			const report = root.querySelector("[data-description-result]");
			report.hidden = !item.error;
			report.className = item.error ? "admin-field__error" : "";
			report.setAttribute("role", item.error ? "alert" : "status");
			report.textContent = item.error || "";
			if (item.error) {
				refused = true;
				report.append(" ", link(item.id));
			}
			describe(item.id, item.warning);
		}
	}
	/** Keeping speaks in the row's card last written in, or under the panel's own cards. */
	function show(name, reason) {
		if (state.disposed) return;
		const line = lastCard?.querySelector?.("[data-card-status]") ?? status;
		if (!line) return;
		line.textContent =
			name === "saving"
				? t("keep.saving")
				: name === "saved"
					? savedAt
						? t("keep.saved", { time: savedAt })
						: ""
					: refused
						? ""
						: t("keep.failed", { reason });
	}
	const keep = () =>
		createRecordKeeper({
			read: values,
			write,
			identify: () => "",
			onState: show,
			onSaved: kept,
			onConflict: () => {},
			schedule,
			cancel: cancelTimer,
		});
	let keeper = keep();
	/** Closed cards go once everything written in them is kept; the next keeping starts afresh. */
	function putAway() {
		if (closing.size === 0 || keeper.dirty() || state.loads.length > 0) return;
		for (const id of closing) {
			placed.get(id)?.remove();
			placed.delete(id);
			places.delete(id);
			state = reduceDescriptions(state, { type: "forget", id }).state;
		}
		closing.clear();
		if (![...placed.values()].includes(lastCard)) lastCard = null;
		keeper.stop();
		keeper = keep();
		savedAt = "";
	}
	function card(item) {
		const fragment = template.content.cloneNode(true);
		for (const element of fragment.querySelectorAll("*")) {
			for (const attribute of [
				"id",
				"for",
				"name",
				"value",
				"data-media-description",
			]) {
				if (element.hasAttribute(attribute))
					element.setAttribute(
						attribute,
						element.getAttribute(attribute).replaceAll(PLACEHOLDER, item.id),
					);
			}
		}
		const root = fragment.querySelector("[data-media-description]");
		fragment.querySelector("[data-description-name]").textContent = item.name;
		fragment.querySelector("[data-description-revision]").value = String(item.revision);
		const prefix = `description_${item.id}__`;
		for (const translation of item.text.translations) {
			for (const field of ["alternativeText", "caption", "credit"]) {
				const input = fragment.querySelector(
					`[name="${prefix}${field}__${translation.locale}"]`,
				);
				if (input) input.value = translation[field];
			}
		}
		fragment.querySelector(`[name="${prefix}decorative"]`).checked =
			item.text.decorative;
		const warning = fragment.querySelector("[data-description-warning]");
		if (warning) {
			warning.hidden = !item.warning;
			warning.textContent = item.warning;
		}
		const place = places.get(item.id);
		if (place && root) {
			// In its row the card listens for itself: the panel's own list is elsewhere.
			placed.set(item.id, root);
			place.append(fragment);
			listen(root, "input", onInput);
			listen(root, "change", onInput);
			listen(root, "focusout", () => flush());
			return;
		}
		cards.append(fragment);
		section.hidden = false;
	}
	async function run(effect) {
		switch (effect.type) {
			case "clear":
				// Everything shown was kept: the next batch starts a fresh keeper.
				keeper.stop();
				keeper = keep();
				savedAt = "";
				if (status) status.textContent = "";
				cards.replaceChildren();
				return;
			case "card":
				card(effect.item);
				return;
			case "load-failed":
				section.hidden = false;
				status.textContent = t("load_failed");
				status.append(" ", link());
				return;
			case "load": {
				try {
					const { response, value } = await request(
						`/media/descriptions?ids=${effect.id}`,
						{ headers: { Accept: "application/json" } },
					);
					if (!response.ok || value?.items?.[0]?.id !== effect.id) throw new Error();
					await send({
						type: "loaded",
						id: effect.id,
						requestId: effect.requestId,
						item: value.items[0],
					});
				} catch {
					await send({
						type: "load-failed",
						id: effect.id,
						requestId: effect.requestId,
					});
				}
				return;
			}
			case "dispose":
				for (const [controller, timer] of controllers) {
					cancelTimer(timer);
					controller.abort();
				}
				controllers.clear();
				keeper.stop();
				for (const remove of listeners.splice(0)) remove();
				if (button) button.hidden = false;
				return;
		}
	}
	async function send(event) {
		const next = reduceDescriptions(state, event);
		state = next.state;
		for (const effect of next.effects) {
			if (state.disposed && effect.type !== "dispose") break;
			await run(effect);
		}
	}
	function listen(target, type, handler) {
		if (typeof target?.addEventListener !== "function") return;
		target.addEventListener(type, handler);
		listeners.push(() => target.removeEventListener(type, handler));
	}
	function onInput(event) {
		const root = event.target?.closest?.("[data-media-description]");
		const id = root?.dataset.mediaDescription;
		if (placed.get(id) === root) lastCard = root;
		if (id) void send({ type: "edit", id }).catch(() => {});
		keeper.change();
	}
	function flush(keepalive = false) {
		if (!state.disposed && keeper.dirty())
			void keeper.flush(keepalive).then(() => putAway());
	}
	// Enter, leaving a card and leaving the page keep what is written, as in the record.
	listen(form, "submit", (event) => {
		event.preventDefault();
		flush();
	});
	listen(section, "input", onInput);
	listen(section, "change", onInput);
	listen(section, "focusout", () => flush());
	listen(view, "online", () => flush());
	listen(view, "pagehide", () => flush(true));
	listen(document, "visibilitychange", () => {
		if (document.visibilityState === "hidden") flush(true);
	});
	if (button) button.hidden = true;
	return {
		async add(media) {
			if (!media?.declaredType?.startsWith("image/") || !ID.test(media.id)) return;
			await send({
				type: "load",
				id: media.id,
				requestId: ++sequence,
				kept: !keeper.dirty(),
			});
		},
		/** Opens an image's card at the end of `place`, its row, moving it there when it is open elsewhere. */
		async open(id, place) {
			if (state.disposed || !ID.test(id) || !place) return null;
			const open = placed.get(id);
			if (open) {
				closing.delete(id);
				places.set(id, place);
				place.append(open);
				open.hidden = false;
				return open;
			}
			putAway();
			places.set(id, place);
			await send({ type: "load", id, requestId: ++sequence, kept: false });
			const root = placed.get(id) ?? null;
			if (!root) places.delete(id);
			return root;
		},
		/** Closes a row's card; what was written in it is kept before it goes. */
		close(id) {
			const root = placed.get(id);
			if (!root || state.disposed) return;
			root.hidden = true;
			closing.add(id);
			if (keeper.dirty()) flush();
			else putAway();
		},
		ready(id) {
			if (state.disposed || !state.ids.includes(id)) return;
			const root = cardOf(id);
			const image = document.createElement("img");
			image.className = "admin-thumbnail";
			image.width = 80;
			image.height = 64;
			image.alt = "";
			image.src = `/media/${id}/thumbnail`;
			root.querySelector(".admin-thumbnail")?.replaceWith(image);
		},
		dispose() {
			void send({ type: "dispose" }).catch(() => {});
		},
	};
}

/**
 * Describe in place: an image row's missing description, a link to the image's page without
 * scripts, becomes the button that opens the image's card in that row. Activating it again, or
 * Escape in the card, closes the card; the line then says what is still missing, or goes once
 * the image is described. While the card is open and complete, the button offers to close it.
 * Images just uploaded open their cards by themselves, without taking the focus.
 */
export function mountDescribeInPlace(document, options = {}) {
	const host = document.querySelector("[data-describe-host]");
	if (!host) return () => {};
	const t = messages(host.querySelector("[data-upload-descriptions]"));
	const warnings = new Map();
	const openedBy = new Map();
	const controls = (id) =>
		[...document.querySelectorAll("button[data-describe]")].filter(
			(control) => control.dataset.descriptionWarning === id,
		);
	/** While its image is being prepared, the line stays a quiet hint. */
	function paint(control, expanded) {
		const warning = warnings.get(control.dataset.descriptionWarning) ?? "";
		const quiet = control.closest("[data-media-pending]") !== null;
		control.setAttribute("aria-expanded", String(expanded));
		control.textContent = expanded && !warning ? t("close") : warning;
		control.hidden = !expanded && !warning;
		control.classList.toggle("admin-field__error", Boolean(warning) && !quiet);
		control.classList.toggle("admin-meta", !warning || quiet);
	}
	const descriptions = mountMediaDescriptions(host, {
		...options,
		onWarning(id, warning) {
			warnings.set(id, warning);
			for (const control of controls(id))
				paint(control, control.getAttribute("aria-expanded") === "true");
		},
	});
	function upgrade(link) {
		const control = document.createElement("button");
		control.type = "button";
		control.className = link.className;
		control.dataset.describe = "";
		control.dataset.descriptionWarning = link.dataset.descriptionWarning ?? "";
		control.dataset.href = link.getAttribute("href") ?? "";
		if (link.hasAttribute("data-describe-open")) control.dataset.describeOpen = "";
		if (ID.test(control.dataset.descriptionWarning))
			warnings.set(
				control.dataset.descriptionWarning,
				link.hidden ? "" : link.textContent,
			);
		control.textContent = link.textContent;
		control.hidden = link.hidden;
		control.setAttribute("aria-expanded", "false");
		link.replaceWith(control);
		return control;
	}
	async function expand(control, focus) {
		const id = control.dataset.descriptionWarning;
		if (!ID.test(id)) return;
		// A poster chosen on this page brought its own need; the video island wrote it in the line.
		if (!warnings.has(id)) warnings.set(id, control.hidden ? "" : control.textContent);
		const card = await descriptions.open(
			id,
			control.closest("li") ?? control.parentElement,
		);
		if (!card) {
			// The image's own page describes it too, and leads back here.
			if (focus && control.dataset.href)
				document.defaultView?.location.assign(control.dataset.href);
			return;
		}
		const previous = openedBy.get(id);
		if (previous && previous !== control) paint(previous, false);
		openedBy.set(id, control);
		card.id = `describe-${id}`;
		control.setAttribute("aria-controls", card.id);
		paint(control, true);
		if (focus) card.querySelector("input:not([type=hidden])")?.focus();
	}
	function collapse(control, focus) {
		const id = control.dataset.descriptionWarning;
		descriptions.close(id);
		if (openedBy.get(id) === control) openedBy.delete(id);
		control.removeAttribute("aria-controls");
		paint(control, false);
		// A described image's line goes; the focus moves to the row's way to its details.
		if (focus)
			(control.hidden
				? control.closest("li")?.querySelector("a[href]")
				: control
			)?.focus();
	}
	const onClick = (event) => {
		const control = event.target?.closest?.("button[data-describe]");
		if (!control) return;
		event.preventDefault();
		if (control.getAttribute("aria-expanded") === "true") collapse(control, true);
		else void expand(control, true);
	};
	const onKey = (event) => {
		if (event.key !== "Escape") return;
		const card = event.target?.closest?.("[data-media-description]");
		const control = card ? openedBy.get(card.dataset.mediaDescription) : null;
		if (!control || control.getAttribute("aria-controls") !== card.id) return;
		event.preventDefault();
		collapse(control, true);
	};
	document.addEventListener("click", onClick);
	document.addEventListener("keydown", onKey);
	const opening = [];
	for (const link of document.querySelectorAll("a[data-describe]")) {
		const control = upgrade(link);
		if (control.dataset.describeOpen !== undefined && !control.hidden)
			opening.push(control);
	}
	void (async () => {
		for (const control of opening) await expand(control, false);
	})();
	return () => {
		document.removeEventListener("click", onClick);
		document.removeEventListener("keydown", onKey);
		descriptions.dispose();
	};
}

if (globalThis.document) mountDescribeInPlace(globalThis.document);
