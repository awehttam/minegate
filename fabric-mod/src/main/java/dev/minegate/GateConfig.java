package dev.minegate;

import com.google.gson.Gson;
import com.google.gson.GsonBuilder;
import net.fabricmc.loader.api.FabricLoader;

import java.io.IOException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.ArrayList;
import java.util.List;

/** config/minegate.json */
public class GateConfig {
	private static final Gson GSON = new GsonBuilder().setPrettyPrinting().create();

	/** Base URL of the MineGate web portal, e.g. https://play.example.com */
	public String gatewayUrl = "http://localhost:3000";
	/** Must match SERVER_API_KEY in the portal's .env */
	public String apiKey = "change-me";
	public int timeoutMs = 4000;
	/** How long a "validated" answer is trusted without re-asking the portal. */
	public int allowedCacheSeconds = 60;
	/** How long a "not validated" answer is cached (keeps repeat joiners from hammering the portal). */
	public int deniedCacheSeconds = 10;
	/** If the portal is unreachable and nothing is cached: true = let the player in, false = kick. */
	public boolean failOpen = false;
	/** UUIDs that always get in (e.g. the server owner), even if the portal is down. */
	public List<String> alwaysAllow = new ArrayList<>();
	/** How long an unvalidated player is held in place to run /redeem before being kicked. */
	public int quarantineSeconds = 300;
	/** Max unvalidated players held at once; extra ones are kicked immediately. */
	public int maxQuarantined = 8;
	/** If true, unvalidated (held) players may send and see chat, /msg, /me etc. Default false = no chat either way. /msg is always blocked. */
	public boolean allowChatWhileHeld = false;
	/** Wrong /redeem attempts allowed before the player is kicked. */
	public int maxRedeemAttempts = 5;
	public String kickMessage = "You need an invite to join this server.";
	public String unavailableMessage = "Invite check is unavailable right now. Please try again shortly.";

	public static GateConfig load() {
		Path path = FabricLoader.getInstance().getConfigDir().resolve("minegate.json");
		try {
			if (Files.exists(path)) {
				GateConfig c = GSON.fromJson(Files.readString(path), GateConfig.class);
				if (c != null) return c;
			}
			GateConfig c = new GateConfig();
			Files.writeString(path, GSON.toJson(c));
			return c;
		} catch (IOException e) {
			throw new RuntimeException("Could not read " + path, e);
		}
	}
}
