import { Injectable, OnModuleDestroy } from "@nestjs/common";
import { Pool } from "pg";

@Injectable()
export class DatabaseService implements OnModuleDestroy {
  private readonly pool: Pool | null;

  constructor() {
    const connectionString = process.env.DATABASE_URL;
    this.pool = connectionString
      ? new Pool({
          connectionString,
          max: Number(process.env.DB_POOL_MAX ?? 5),
          idleTimeoutMillis: 10_000,
          connectionTimeoutMillis: 5_000,
          ssl: process.env.PGSSLMODE === "require" ? { rejectUnauthorized: false } : undefined,
        })
      : null;
  }

  get configured(): boolean {
    return this.pool !== null;
  }

  async ping(): Promise<boolean> {
    if (!this.pool) return false;
    try {
      await this.pool.query("SELECT 1");
      return true;
    } catch {
      return false;
    }
  }

  async onModuleDestroy(): Promise<void> {
    await this.pool?.end();
  }
}