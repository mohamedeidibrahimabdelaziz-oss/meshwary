import { HealthController } from "./health.controller";
describe("HealthController", () => {
  it("returns a stable health payload", () => {
    expect(new HealthController().check()).toEqual({ status: "ok", service: "meshwary-api" });
  });
});