import { Controller, Get, ServiceUnavailableException } from "@nestjs/common";
import { DatabaseService } from "./database/database.service";

@Controller("health")
export class HealthController {
  constructor(private readonly database: DatabaseService) {}

  @Get()
  check() {
    return { status: "ok", service: "meshwary-api", databaseConfigured: this.database.configured };
  }

  @Get("ready")
  async readiness() {
    const databaseReady = await this.database.ping();
    if (!databaseReady) {
      throw new ServiceUnavailableException({
        status: "not_ready",
        service: "meshwary-api",
        dependencies: { database: this.database.configured ? "unavailable" : "not_configured" },
      });
    }
    return { status: "ready", service: "meshwary-api", dependencies: { database: "connected" } };
  }
}