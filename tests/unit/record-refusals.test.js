import assert from "node:assert/strict";
import test from "node:test";
import {
	leadTo,
	refusedFields,
	sayRefused,
} from "../../engine/src/cms/conventional/client/record-refusals.js";

/** Just enough of an element for the refusal sentence: order, labels, details and focus. */
function element(order, { label = null, legend = "", localName = "fieldset" } = {}) {
	const node = {
		order,
		localName,
		parentElement: null,
		dataset: label === null ? {} : { fieldLabel: label },
		attributes: new Map(),
		focused: false,
		scrolled: false,
		controls: [],
		closest: (selector) =>
			selector === "[data-field-label]" && label !== null ? node : null,
		querySelector: (selector) =>
			selector === "[data-keep-invalid]"
				? (node.controls.find((control) => control.invalid) ?? null)
				: legend
					? { textContent: legend }
					: null,
		querySelectorAll: () => node.controls,
		matches: () => false,
		compareDocumentPosition: (other) => (other.order < order ? 2 : 4),
		hasAttribute: (name) => node.attributes.has(name),
		setAttribute: (name, value) => node.attributes.set(name, value),
		focus() {
			node.focused = true;
		},
		scrollIntoView() {
			node.scrolled = true;
		},
	};
	return node;
}

function control(name, { visible = true, invalid = false } = {}) {
	return {
		name,
		invalid,
		focused: false,
		classList: { contains: () => false },
		matches: (selector) => invalid && selector === "[data-keep-invalid]",
		checkVisibility: () => visible,
		focus() {
			this.focused = true;
		},
		scrollIntoView() {},
	};
}

function page(fields) {
	const document = {
		documentElement: { lang: "en" },
		getElementById: (id) => fields[id] ?? null,
		createElement: (name) => {
			const listeners = {};
			return {
				localName: name,
				textContent: "",
				addEventListener: (type, handler) => {
					listeners[type] = handler;
				},
				click: () => listeners.click?.(),
			};
		},
	};
	const form = {
		ownerDocument: document,
		contains: (node) => Object.values(fields).includes(node),
	};
	return { document, form };
}

test("refused fields keep the form's order and the labels the form gives them", () => {
	const film = element(2, { label: "Reference film" });
	const title = element(1, { legend: "Title *" });
	const { form } = page({ "field-film": film, "field-title": title });
	const fields = refusedFields(form, {
		film: "Reference film: Choose this video's opening frame.",
		title: "Title is too long.",
		gone: "A field this page no longer shows.",
	});
	assert.deepEqual(
		fields.map((field) => [field.id, field.label]),
		[
			["title", "Title"],
			["film", "Reference film"],
		],
	);
	assert.deepEqual(refusedFields(form, {}), []);
	assert.deepEqual(refusedFields(form, undefined), []);
});

test("the sentence names each field as a button that leads to its marked control", () => {
	const film = element(1, { label: "Reference film" });
	const address = control("film__url", { invalid: true });
	film.controls = [control("film__title"), address];
	const details = { localName: "details", open: false, parentElement: null };
	film.parentElement = details;
	const { form, document } = page({ "field-film": film });
	const node = {
		ownerDocument: document,
		parts: [],
		replaceChildren(...parts) {
			this.parts = parts;
		},
	};
	sayRefused(node, refusedFields(form, { film: "x" }), "To continue, check {fields}.");
	assert.equal(node.parts[0], "To continue, check ");
	assert.equal(node.parts.at(-1), ".");
	const button = node.parts.find((part) => typeof part !== "string");
	assert.equal(button.type, "button");
	assert.equal(button.textContent, "Reference film");
	button.click();
	assert.equal(details.open, true, "a folded section opens");
	assert.equal(address.focused, true, "the control the refusal marked takes the focus");
});

test("leading to a field without a usable control focuses the field itself", () => {
	const field = element(1, { label: "Gallery" });
	field.controls = [control("hidden", { visible: false })];
	leadTo(field);
	assert.equal(field.attributes.get("tabindex"), "-1");
	assert.equal(field.focused, true);
	assert.equal(field.scrolled, true);
});
