import { HealthController } from "./health.controller";
import { DatabaseService } from "./database/database.service";

describe("HealthController", () => {
  const database = {
    configured: false,
    ping: jest.fn().mockResolvedValue(false),
  } as unknown as DatabaseService;

  const controller = new HealthController(database);

  beforeEach(() => jest.clearAllMocks());

  it("returns a stable health payload", () => {
    expect(controller.check()).toEqual({
      status: "ok",
      service: "meshwary-api",
      databaseConfigured: false,
    });
  });

  it("reports database readiness only when the database responds", async () => {
    await expect(controller.readiness()).rejects.toMatchObject({
      status: 503,
    });
    expect(database.ping).toHaveBeenCalledTimes(1);
  });
});
