/** Foundation only: no Redis connection or jobs start until configured and reviewed. */
export const DOCUMENT_QUEUE_NAME = "document-generation";
export const workerStatus = "not-started" as const;
