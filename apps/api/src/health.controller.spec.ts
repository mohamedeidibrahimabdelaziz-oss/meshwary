import { Controller, Get } from "@nestjs/common";
@Controller("health") class HealthController { @Get() check() { return { status: "ok", service: "meshwary-api" as const }; } }
describe("HealthController", () => { it("returns a stable health payload", () => { expect(new HealthController().check()).toEqual({ status: "ok", service: "meshwary-api" }); }); });