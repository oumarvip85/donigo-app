// D51 : libellés des véhicules issus du catalogue du super administrateur (aucune liste figée).
import { reactive } from 'vue';
import { get } from './api.js';

export const VEH = reactive({});
export const VEH_LIST = reactive([]);
let pending = null;

export function loadVehicles(force = false) {
  if (!pending || force) {
    pending = get('/vehicle-types').then((r) => {
      Object.keys(VEH).forEach((k) => delete VEH[k]);
      VEH_LIST.splice(0, VEH_LIST.length, ...r.data);
      r.data.forEach((v) => { VEH[v.value] = v.label; });
      return r.data;
    }).catch((e) => { pending = null; throw e; });
  }
  return pending;
}
loadVehicles().catch(() => {});
