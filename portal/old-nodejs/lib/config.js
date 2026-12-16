// Central config: defaults, overridden by environment variables (see .env.example).
const env = process.env;

export const defaults = {
  publicUrl: 'http://localhost:3000',
  port: 3000,
  tosVersion: '1',
  serverName: 'Minecraft Server',
  serverAddress: 'localhost',
  playUrlTemplate: 'minecraft://{address}',
  sessionMaxAgeMs: 2 * 3600e3,
  sessionSecret: 'dev-only-secret',
};

export const config = {
  publicUrl: (env.PUBLIC_URL || defaults.publicUrl).replace(/\/+$/, ''),
  port: Number(env.PORT || defaults.port),
  tosVersion: env.TOS_VERSION || defaults.tosVersion,
  serverName: env.MC_SERVER_NAME || defaults.serverName,
  serverAddress: env.MC_SERVER_ADDRESS || defaults.serverAddress,
  playUrlTemplate: env.PLAY_URL_TEMPLATE || defaults.playUrlTemplate,
  sessionMaxAgeMs: defaults.sessionMaxAgeMs,
  sessionSecret: env.SESSION_SECRET || defaults.sessionSecret,
};
