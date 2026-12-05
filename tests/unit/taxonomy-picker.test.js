import assert from "node:assert/strict";
import test from "node:test";
import {
	firstActive,
	mountTaxonomyPickers,
	nextActive,
	termOptions,
} from "../../engine/src/cms/conventional/client/taxonomy-picker.js";

const response = {
	query: "kitchen",
	matches: [
		{ id: "a", label: "Kitchen", meta: "Used by 40 entries", exact: true },
		{ id: "b", label: "kitchen table", meta: "Used by 1 entry", exact: false },
		{ id: "c", label: "old kitchen", meta: "Not used yet", deprecated: true },
		{ id: "d", label: "sunlit kitchen", meta: "Used by 13 entries" },
	],
	existing: { id: "a", text: "" },
	create: null,
};

test("options keep the server's order, mark attached and deprecated terms, and lead with the existing one", () => {
	const options = termOptions(response, ["b"]);
	assert.deepEqual(
		options.map((option) => [
			option.id,
			option.selected,
			option.disabled,
			option.existing,
		]),
		[
			["a", false, false, true],
			["b", true, true, false],
			["c", false, true, false],
			["d", false, false, false],
		],
	);
	assert.equal(options.length, 4, "an exact name offers no Create");
});

test("Create comes last, only when the server offers it", () => {
	const options = termOptions(
		{
			matches: [{ id: "a", label: "kitchen garden" }],
			create: "Create tag “kitchen & garden”",
		},
		["a"],
	);
	assert.deepEqual(
		options.map((option) => [option.kind, option.disabled]),
		[
			["term", true],
			["create", false],
		],
	);
	assert.equal(
		firstActive(options),
		1,
		"an attached match is skipped; Create is what Enter chooses",
	);
	assert.deepEqual(termOptions(null, []), [], "no response, no options");
});

test("arrows move over the options that can be chosen and wrap around", () => {
	const options = termOptions(response, ["b"]);
	assert.equal(firstActive(options), 0, "the best match is highlighted first");
	assert.equal(
		nextActive(options, 0, 1),
		3,
		"attached and deprecated terms are skipped",
	);
	assert.equal(nextActive(options, 3, 1), 0, "down from the last wraps to the first");
	assert.equal(nextActive(options, 0, -1), 3, "up from the first wraps to the last");
	assert.equal(
		nextActive(options, -1, -1),
		3,
		"up with nothing highlighted goes to the last",
	);
	assert.equal(nextActive([], -1, 1), -1, "nothing to move to");
	assert.equal(
		nextActive(termOptions(response, ["a", "b", "d"]), 0, 1),
		-1,
		"nothing that can be chosen",
	);
});

test("without fetch the native search is left as it is", () => {
	const form = { querySelectorAll: () => [], querySelector: () => null };
	const dispose = mountTaxonomyPickers(form, {});
	assert.equal(typeof dispose, "function");
	dispose();
});
