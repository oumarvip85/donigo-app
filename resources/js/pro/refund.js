export const REASONS = { claim: 'Réclamation approuvée', cancellation: 'Annulation', service_failure: 'Défaut de service', duplicate_payment: 'Paiement en double', goodwill: 'Geste commercial', other: 'Autre' };
export const METHODS = { original_method: 'Moyen de paiement initial', mobile_money: 'Mobile Money', cash: 'Espèces', bank_transfer: 'Virement bancaire' };
export const RS = { requested: 'Demandé', approved: 'Approuvé (non versé)', rejected: 'Refusé', paid: 'Versé' };
export const opts = (o) => Object.entries(o).map(([value, label]) => ({ value, label }));
