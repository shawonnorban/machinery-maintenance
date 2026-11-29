"use client";

import { createContext, useContext } from "react";

/*
 * What the signed-in person may do with Pre-Budget's papers (user,
 * 2026-11-29): Print (prebudget.print — Store's stock papers and approval
 * signers too) and Excel (prebudget.export). The page sets it once; every
 * Print / Excel button reads it, and the API refuses what is hidden anyway.
 */
const PbPermsContext = createContext({ print: true, export: true, stockPrint: true });

export function PbPerms({ value, children }) {
  return <PbPermsContext.Provider value={value}>{children}</PbPermsContext.Provider>;
}

export function usePbPerms() {
  return useContext(PbPermsContext);
}
