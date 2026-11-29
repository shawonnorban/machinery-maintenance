/** Support's words and status colours, shared by its two screens (user, 2026-11-28). */
import { t } from "../lib/i18n";

export const st = (key, params) => t("mobile", `sup.${key}`, params);
export const STATUS_TONE = { OPEN: ["#DBEAFE", "#1D4ED8"], IN_PROGRESS: ["#FEF3C7", "#B45309"], RESOLVED: ["#DCFCE7", "#15803D"], CLOSED: ["#F1F5F9", "#475569"] };
