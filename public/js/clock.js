// The clock the vault's dates come from, in one place so tests can set it. Stamps are PHP's gmdate('Y-m-d\TH:i:s\Z').
export const clock = {
  now: () => new Date(),
  stamp() { return this.now().toISOString().replace(/\.\d{3}Z$/, 'Z'); },
};
