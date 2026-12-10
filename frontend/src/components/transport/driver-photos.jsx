"use client";

import { useState, useTransition } from "react";
import { Camera } from "lucide-react";
import { useRouter } from "next/navigation";
import { Modal } from "@/components/ui/modal";
import { Button } from "@/components/ui/button";
import { Select } from "@/components/ui/select";
import { useToastManager } from "@/components/ui/toast";
import { useT } from "@/lib/i18n";
import { driverPhotos } from "@/app/(app)/transport/[screen]/actions";
import { PhotoInput } from "./photo-input";

/**
 * Transport → Drivers → Photos (user, 2026-12-02): a driver's own photo and
 * his driving licence's, taken with the camera or picked from the computer.
 * The photo is his face in the drivers' app and in Chat; the licence's is
 * kept with his licence number and expiry. The driver can also take both
 * himself in the app (Account).
 *
 * @param {{ drivers: {id: string, name: string, driver_code: string|null}[] }} props
 */
function DriverPhotosButton({ drivers }) {
  const t = useT("transport");
  const toast = useToastManager();
  const router = useRouter();
  const [open, setOpen] = useState(false);
  const [driver, setDriver] = useState("");
  const [photo, setPhoto] = useState(null);
  const [licence, setLicence] = useState(null);
  const [busy, startTransition] = useTransition();

  function save() {
    startTransition(async () => {
      const r = await driverPhotos(driver, { ...(photo ? { photo_id: photo } : {}), ...(licence ? { licence_photo_id: licence } : {}) });
      if (r.status !== "ok") {
        toast.add({ title: Object.values(r.errors ?? {})[0]?.[0] ?? r.message, type: "danger" });
        return;
      }
      toast.add({ title: t("dphoto.saved"), type: "success" });
      setOpen(false);
      setDriver("");
      setPhoto(null);
      setLicence(null);
      router.refresh();
    });
  }

  return (
    <>
      <Button variant="outline" onClick={() => setOpen(true)}>
        <Camera /> {t("dphoto.btn")}
      </Button>
      {open ? (
        <Modal open onOpenChange={(n) => !n && setOpen(false)} title={t("dphoto.title")} description={t("dphoto.hint")}>
          <div className="flex flex-col gap-4">
            <label className="flex flex-col gap-1.5 text-sm font-semibold">
              {t("f.driver")} *
              <Select value={driver} onValueChange={setDriver} options={drivers.map((d) => ({ value: d.id, label: `${d.name} — ${d.driver_code ?? ""}` }))} placeholder={t("adv.pick_driver")} />
            </label>
            <PhotoInput label={t("dphoto.photo")} value={photo} onChange={setPhoto} required={false} hint={t("dphoto.photo_hint")} />
            <PhotoInput label={t("dphoto.licence")} value={licence} onChange={setLicence} required={false} hint={t("dphoto.licence_hint")} />
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setOpen(false)}>
                {t("bill.close")}
              </Button>
              <Button onClick={save} disabled={busy || !driver || (!photo && !licence)}>
                {t("save")}
              </Button>
            </div>
          </div>
        </Modal>
      ) : null}
    </>
  );
}

export { DriverPhotosButton };
