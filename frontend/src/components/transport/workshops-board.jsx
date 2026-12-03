"use client";

import { useState, useTransition } from "react";
import { GitMerge } from "lucide-react";
import { useRouter } from "next/navigation";
import { RecordsGrid } from "@/components/erp/records-grid";
import { DialogFormButton } from "@/components/erp/dialog-form-button";
import { Modal } from "@/components/ui/modal";
import { Button } from "@/components/ui/button";
import { Select } from "@/components/ui/select";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { createResource, updateResource, workshopMerge } from "@/app/(app)/transport/[screen]/actions";
import { money } from "./shared";

/**
 * Transport → Setup → Workshops (AnnotechERP 39; user, 2026-12-02). The
 * places vehicles are repaired at, picked from this list on a maintenance
 * bill. The names already on the old bills came in as workshops, spelling
 * variants and all — Merge moves a variant's bills to the right workshop
 * ("JK Motors" into "J K Motors") and removes the variant.
 *
 * @param {{ rows: object[], canManage: boolean }} props
 */
function WorkshopsBoard({ rows, canManage }) {
  const t = useT("transport");
  const toast = useToastManager();
  const router = useRouter();
  const [merging, setMerging] = useState(null);
  const [into, setInto] = useState("");
  const [busy, startTransition] = useTransition();

  const fields = [
    { name: "code", label: t("f.code"), placeholder: "WS-001", help: t("ws.code_hint") },
    { name: "name", label: t("f.name"), required: true },
    { name: "contact_person", label: t("f.contact_person") },
    { name: "phone", label: t("f.phone"), placeholder: "01XXXXXXXXX" },
    { name: "address", label: t("f.address"), type: "textarea" },
    { name: "remarks", label: t("f.remarks"), type: "textarea" },
    { name: "active", label: t("f.active"), type: "checkbox", default: true, help: t("f.active_hint") },
  ];
  const columns = [
    { key: "code", label: t("f.code"), type: "mono" },
    { key: "name", label: t("f.name") },
    { key: "contact_person", label: t("f.contact_person") },
    { key: "phone", label: t("f.phone") },
    { key: "bills", label: t("f.bills"), type: "number" },
    { key: "amount", label: t("f.amount"), type: "number", format: money },
    { key: "active", label: t("f.status"), type: "status" },
  ];

  function merge() {
    startTransition(async () => {
      const result = await workshopMerge(merging.id, into);
      if (result.status !== "ok") {
        toast.add({ title: Object.values(result.errors ?? {})[0]?.[0] ?? result.message, type: "danger" });
        return;
      }
      toast.add({ title: t("ws.merged", { n: result.data.moved, into: result.data.into }), type: "success" });
      setMerging(null);
      setInto("");
      router.refresh();
    });
  }

  return (
    <>
      <RecordsGrid
        exportName="transport-workshops"
        rows={rows}
        header={{
          title: t("ws.title", { count: rows.length }),
          searchLabel: t("bill.filters"),
          action: canManage ? (
            <DialogFormButton variant="primary" label={t("ws.new")} title={t("ws.new")} fields={fields} action={createResource.bind(null, "transport-workshops", ["active"])} submitLabel={t("save")} />
          ) : null,
        }}
        emptyText={t("ws.empty")}
        columns={columns}
        view={{ label: t("view"), title: t("screens.workshops"), titleKey: "name", fields: [...columns, { key: "address", label: t("f.address"), span: 2 }, { key: "remarks", label: t("f.remarks"), span: 2 }] }}
        edit={canManage ? { fields, columns: 2, action: updateResource.bind(null, "transport-workshops", ["active"]), title: t("ws.edit"), submitLabel: t("save") } : undefined}
        rowActions={canManage ? [{ key: "merge", label: t("ws.merge"), icon: <GitMerge className="size-4" />, onClick: (r) => setMerging(r) }] : []}
      />
      {merging ? (
        <Modal open onOpenChange={(next) => !next && setMerging(null)} title={t("ws.merge_title", { name: merging.name })}>
          <div className="flex flex-col gap-3">
            <p className="text-sm text-foreground-muted">{t("ws.merge_hint", { n: merging.bills })}</p>
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("ws.merge_into")} *
              <Select value={into} onValueChange={setInto} options={rows.filter((w) => w.id !== merging.id).map((w) => ({ value: w.id, label: `${w.name} (${w.code})` }))} placeholder={t("ws.pick")} />
            </label>
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setMerging(null)}>
                {t("bill.close")}
              </Button>
              <Button variant="danger" onClick={merge} disabled={busy || !into}>
                <GitMerge /> {t("ws.merge")}
              </Button>
            </div>
          </div>
        </Modal>
      ) : null}
    </>
  );
}

export { WorkshopsBoard };
