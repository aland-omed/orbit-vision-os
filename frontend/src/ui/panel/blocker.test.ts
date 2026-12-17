import { expect, it } from "vitest";
import { blockerKind } from "./blocker";

it("explains an obsolete workflow separately from credentials and generic policy", () => {
    expect(blockerKind({ reason_code: "policy", detail: { error: "definition_missing" } })).toBe("workflow_unavailable");
    expect(blockerKind({ reason_code: "policy", detail: { test_mode: true } })).toBe("test_mode");
    expect(blockerKind({ reason_code: "policy", detail: { error: "something_else" } })).toBe("policy");
});
