import { around, listParts } from "./live-preview-missing.js";

/**
 * What keeping still refuses. Everything else of the record is kept; an action that would leave
 * the page, and with it a refused value, says so in place instead, naming each field as a
 * button that leads to it, as the live preview names the fields it still needs.
 */

const FOCUSABLE =
	"input:not([type=hidden]):not([disabled]), textarea:not([disabled]), select:not([disabled]), button:not([disabled]), [contenteditable=true], summary";

/** The refused fields the form shows, in form order, each with the label the form gives it. */
export function refusedFields(form, errors) {
	const document = form.ownerDocument;
	const fields = [];
	for (const id of Object.keys(errors ?? {})) {
		const element = document.getElementById(`field-${id}`);
		if (!element || !form.contains(element)) continue;
		const named = element.closest("[data-field-label]");
		const words =
			named?.dataset.fieldLabel ??
			element.querySelector(":scope > legend, :scope > label")?.textContent ??
			"";
		const label = words.replace(/\s*\*\s*$/, "").trim() || id;
		fields.push({ id, element, label });
	}
	const before = 2; // Node.DOCUMENT_POSITION_PRECEDING
	return fields.sort((a, b) =>
		a.element.compareDocumentPosition(b.element) & before ? 1 : -1,
	);
}

/** Opens what hides the field and focuses the control its error marks, or its first control. */
export function leadTo(element) {
	for (let node = element; node; node = node.parentElement)
		if (node.localName === "details") node.open = true;
	const usable = (candidate) =>
		(candidate.checkVisibility?.() ?? candidate.getClientRects().length > 0) &&
		!candidate.classList?.contains("admin-help-control__toggle");
	const marked = element.matches("[data-keep-invalid]")
		? element
		: element.querySelector("[data-keep-invalid]");
	// A control in a language panel that is hidden comes into view as it takes the focus.
	const control =
		marked ??
		[...element.querySelectorAll(FOCUSABLE)].find(usable) ??
		(element.matches(FOCUSABLE) ? element : null);
	const target = control ?? element;
	if (!control && !element.hasAttribute("tabindex"))
		element.setAttribute("tabindex", "-1");
	target.focus({ preventScroll: true });
	target.scrollIntoView({ block: "center" });
}

/** Writes `pattern`, such as "To continue, check {fields}.", into `node`: each name leads to its field. */
export function sayRefused(node, fields, pattern) {
	const document = node.ownerDocument;
	const [before, after] = around(pattern);
	let index = 0;
	const parts = listParts(
		fields.map((field) => field.label),
		document.documentElement?.lang || undefined,
	).map((part) => {
		if (part.type !== "element") return part.value;
		const field = fields[index++];
		if (!field) return part.value;
		const button = document.createElement("button");
		button.type = "button";
		button.className = "admin-live__field";
		button.textContent = part.value;
		button.addEventListener("click", () => leadTo(field.element));
		return button;
	});
	node.replaceChildren(before, ...parts, after);
}
