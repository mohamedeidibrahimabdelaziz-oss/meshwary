import "reflect-metadata";
import { NestFactory } from "@nestjs/core";
import { Module, Controller, Get } from "@nestjs/common";
@Controller("health")
class HealthController { @Get() check() { return { status: "ok", service: "meshwary-api" as const }; } }
@Module({ controllers: [HealthController] }) class AppModule {}
async function bootstrap() { const app = await NestFactory.create(AppModule); app.enableShutdownHooks(); await app.listen(Number(process.env.API_PORT ?? 4000), "0.0.0.0"); }
void bootstrap();
