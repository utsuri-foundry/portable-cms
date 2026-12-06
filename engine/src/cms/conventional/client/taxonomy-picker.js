/**
 * Taxonomy fields: matches while typing, over the native search that keeps working without scripts.
 * Choosing a match attaches it at once, as a chip the record keeps like any other value; creating a
 * term goes through the native form, which reuses an existing term rather than making a twin. On a
 * term's own page, the note under its label follows the label being typed.
 */

/** The options a response offers: matches first, the existing look-alike leading, then Create. */
export function termOptions(response, selected) {
	const chosen = new Set(selected);
	const options = (response?.matches ?? []).map((match) => ({
		kind: "term",
		id: match.id,
		label: match.label,
		meta: match.meta ?? "",
		selected: chosen.has(match.id),
		disabled: chosen.has(match.id) || match.deprecated === true,
		deprecated: match.deprecated === true,
		existing: response?.existing?.id === match.id,
	}));
	if (typeof response?.create === "string")
		options.push({ kind: "create", label: response.create, disabled: false });
	return options;
}

/** The next option to highlight, skipping the ones that cannot be chosen; -1 when none can. */
export function nextActive(options, current, step) {
	const count = options.length;
	if (!count) return -1;
	for (let offset = 1; offset <= count; offset++) {
		const index =
			((((current < 0 && step < 0 ? 0 : current) + step * offset) % count) + count) %
			count;
		if (!options[index].disabled) return index;
	}
	return -1;
}

/** The first option a plain Enter would choose: the best enabled match, or Create. */
export function firstActive(options) {
	return options.findIndex((option) => !option.disabled);
}

export function mountTaxonomyPickers(form, window = form.ownerDocument.defaultView) {
	const disposers = [...form.querySelectorAll("[data-term-picker]")].map((picker) =>
		mountTaxonomyPicker(picker, form, window),
	);
	const note = form.querySelector("[data-term-note]");
	if (note) disposers.push(mountTermNote(note, form, window));
	return () => {
		for (const dispose of disposers) dispose();
	};
}

function mountTaxonomyPicker(picker, form, window) {
	const document = picker.ownerDocument;
	const input = picker.querySelector("[data-term-query]");
	const template = picker.querySelector("template[data-term-chip]");
	const chips = picker.querySelector("[data-term-selections]");
	if (!input || !template || !chips || !window.fetch) return () => {};
	const field = picker.dataset.termPicker;
	const maximum = Number(picker.dataset.termMaximum) || Number.POSITIVE_INFINITY;
	const list = document.createElement("ul");
	list.id = `term-options-${field}`;
	list.className = "admin-term-options";
	list.setAttribute("role", "listbox");
	list.setAttribute(
		"aria-label",
		picker.querySelector(`label[for="${input.id}"]`)?.textContent ?? "",
	);
	list.hidden = true;
	const hint = document.createElement("p");
	hint.className = "admin-help admin-term-hint";
	hint.hidden = true;
	const status = document.createElement("p");
	status.className = "admin-visually-hidden";
	status.setAttribute("role", "status");
	status.setAttribute("aria-live", "polite");
	const box = input.closest(".admin-term-search") ?? input.parentElement;
	box.after(hint, list, status);
	input.setAttribute("role", "combobox");
	input.setAttribute("aria-autocomplete", "list");
	input.setAttribute("aria-expanded", "false");
	input.setAttribute("aria-controls", list.id);
	let options = [];
	let active = -1;
	let timer = 0;
	let request = null;
	let texts = { selected: "", deprecated: "", added: "" };
	const selected = () =>
		[...chips.querySelectorAll('input[type="hidden"]')].map((each) => each.value);
	const close = () => {
		list.hidden = true;
		list.replaceChildren();
		options = [];
		hint.hidden = true;
		input.setAttribute("aria-expanded", "false");
		input.removeAttribute("aria-activedescendant");
		active = -1;
	};
	const highlight = (index) => {
		active = index;
		for (const [position, item] of [...list.children].entries())
			item.setAttribute("aria-selected", position === index ? "true" : "false");
		const item = list.children[index];
		if (item) {
			input.setAttribute("aria-activedescendant", item.id);
			item.scrollIntoView?.({ block: "nearest" });
		} else input.removeAttribute("aria-activedescendant");
	};
	const draw = (response) => {
		texts = {
			selected: response.selected ?? "",
			deprecated: response.deprecated ?? "",
			added: response.added ?? "",
		};
		options = termOptions(response, selected());
		list.replaceChildren(
			...options.map((option, index) => {
				const item = document.createElement("li");
				item.id = `${list.id}-${index}`;
				item.setAttribute("role", "option");
				item.setAttribute("aria-selected", "false");
				if (option.disabled) item.setAttribute("aria-disabled", "true");
				item.className =
					option.kind === "create"
						? "admin-term-option admin-term-option--create"
						: "admin-term-option";
				const name = document.createElement("span");
				name.textContent = option.label;
				item.append(name);
				const meta = [
					option.meta,
					option.selected ? texts.selected : option.deprecated ? texts.deprecated : "",
				]
					.filter(Boolean)
					.join(" · ");
				if (meta) {
					const small = document.createElement("small");
					small.className = "admin-meta";
					small.textContent = meta;
					item.append(small);
				}
				item.addEventListener("mousedown", (event) => event.preventDefault());
				item.addEventListener("click", () => choose(index));
				return item;
			}),
		);
		hint.textContent = response.existing?.text ?? "";
		hint.hidden = !response.existing?.text;
		status.textContent = [response.status, response.existing?.text]
			.filter(Boolean)
			.join(" ");
		list.hidden = options.length === 0;
		input.setAttribute("aria-expanded", list.hidden ? "false" : "true");
		highlight(firstActive(options));
		// The native results answered an earlier search; the list now answers the box. Their controls
		// leave the form too, so Create sends the typed text and not an earlier one.
		for (const results of picker.querySelectorAll("[data-term-results]")) {
			results.hidden = true;
			for (const control of results.querySelectorAll("input")) control.disabled = true;
		}
	};
	const ask = async () => {
		const query = input.value.trim();
		request?.abort();
		if (!query) {
			close();
			return;
		}
		const controller = new window.AbortController();
		request = controller;
		try {
			const response = await window.fetch(
				`${picker.dataset.termEndpoint}?_matches=1&q=${encodeURIComponent(query)}`,
				{
					headers: { accept: "application/json" },
					credentials: "same-origin",
					signal: controller.signal,
				},
			);
			if (!response.ok || request !== controller) return;
			const body = await response.json();
			if (request === controller && input.value.trim() === query) draw(body);
		} catch {
			// Offline or superseded: the native Search button still answers.
		}
	};
	const attach = (option) => {
		if (selected().includes(option.id) || selected().length >= maximum) return;
		const previous = chips.lastElementChild;
		const chip = template.content.firstElementChild.cloneNode(true);
		const fill = (text) =>
			text.replaceAll("{name}", option.label).replaceAll("{id}", option.id);
		for (const element of [chip, ...chip.querySelectorAll("*")]) {
			for (const attribute of [...element.attributes])
				element.setAttribute(attribute.name, fill(attribute.value));
			for (const node of element.childNodes)
				if (node.nodeType === 3) node.textContent = fill(node.textContent);
		}
		const value = chip.querySelector("input[data-term-name]");
		value.name = value.dataset.termName;
		value.removeAttribute("data-term-name");
		// A chip at the end moves only earlier; the one it follows can now move later.
		chip.querySelector('button[value^="down:"]')?.remove();
		if (!previous) chip.querySelector('button[value^="up:"]')?.remove();
		const down = template.content.querySelector('button[value^="down:"]');
		if (previous && down && !previous.querySelector('button[value^="down:"]')) {
			const id = previous.querySelector('input[type="hidden"]')?.value ?? "";
			const name = previous.querySelector("span")?.textContent ?? "";
			const button = down.cloneNode(true);
			button.value = button.value.replace("{id}", id);
			button.setAttribute(
				"aria-label",
				button.getAttribute("aria-label").replace("{name}", name),
			);
			previous.querySelector(".admin-selection__actions")?.append(button);
		}
		chips.append(chip);
		// The record keeps its values through the form's own events.
		value.dispatchEvent(new window.Event("change", { bubbles: true }));
		input.value = "";
		close();
		status.textContent = texts.added.replace("{label}", option.label);
		input.focus();
	};
	const create = () => {
		const button = document.createElement("button");
		button.type = "submit";
		button.name = "_editor_action";
		button.value = `term:${field}`;
		button.formNoValidate = true;
		button.hidden = true;
		picker.append(button);
		form.requestSubmit(button);
		button.remove();
	};
	const choose = (index) => {
		const option = options[index];
		if (!option || option.disabled) return;
		if (option.kind === "create") create();
		else attach(option);
	};
	const onInput = () => {
		window.clearTimeout(timer);
		timer = window.setTimeout(() => void ask(), 150);
	};
	const onKey = (event) => {
		if (event.isComposing) return;
		const open = !list.hidden;
		if (event.key === "ArrowDown" || event.key === "ArrowUp") {
			event.preventDefault();
			if (!open) {
				void ask();
				return;
			}
			highlight(nextActive(options, active, event.key === "ArrowDown" ? 1 : -1));
		} else if (event.key === "Enter" && open && active >= 0) {
			// The record's own Enter handling would run a native search; the highlighted option answers instead.
			event.preventDefault();
			event.stopPropagation();
			choose(active);
		} else if (event.key === "Escape" && open) {
			event.preventDefault();
			event.stopPropagation();
			close();
		}
	};
	const onBlur = () =>
		window.setTimeout(() => {
			if (document.activeElement !== input) close();
		}, 0);
	input.addEventListener("input", onInput);
	input.addEventListener("keydown", onKey);
	input.addEventListener("blur", onBlur);
	// After a native action in this field (a new term, a removal) the box is where work goes on.
	if (picker.hasAttribute("autofocus") && document.activeElement === picker)
		input.focus();
	return () => {
		window.clearTimeout(timer);
		request?.abort();
		input.removeEventListener("input", onInput);
		input.removeEventListener("keydown", onKey);
		input.removeEventListener("blur", onBlur);
		for (const attribute of [
			"role",
			"aria-autocomplete",
			"aria-expanded",
			"aria-controls",
			"aria-activedescendant",
		])
			input.removeAttribute(attribute);
		hint.remove();
		list.remove();
		status.remove();
	};
}

function mountTermNote(note, form, window) {
	const inputs = [...form.querySelectorAll('input[name^="label__"]')];
	if (!inputs.length || !window.fetch) return () => {};
	let timer = 0;
	let request = null;
	const ask = async () => {
		request?.abort();
		const controller = new window.AbortController();
		request = controller;
		const query = new window.URLSearchParams({ _rename_note: "1" });
		for (const each of inputs) query.set(each.name, each.value);
		try {
			const response = await window.fetch(`${note.dataset.termNote}?${query}`, {
				headers: { accept: "application/json" },
				credentials: "same-origin",
				signal: controller.signal,
			});
			if (!response.ok || request !== controller) return;
			const body = await response.json();
			if (request !== controller || !Array.isArray(body.lines)) return;
			note.replaceChildren(
				...body.lines.map((line) => {
					const paragraph = note.ownerDocument.createElement("p");
					paragraph.textContent = String(line);
					return paragraph;
				}),
			);
		} catch {
			// The note keeps what the page said when it was drawn.
		}
	};
	const onInput = (event) => {
		if (!inputs.includes(event.target)) return;
		window.clearTimeout(timer);
		timer = window.setTimeout(() => void ask(), 300);
	};
	form.addEventListener("input", onInput);
	return () => {
		window.clearTimeout(timer);
		request?.abort();
		form.removeEventListener("input", onInput);
	};
}
