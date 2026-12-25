package dev.minegate;

import com.google.gson.Gson;
import com.google.gson.JsonObject;
import net.minecraft.commands.arguments.StringArgument;
import net.fabricmc.api.DedicatedServerModInitializer;
import net.fabricmc.fabric.api.command.v2.CommandRegistrationCallback;
import net.fabricmc.fabric.api.event.lifecycle.v1.ServerTickEvents;
import net.fabricmc.fabric.api.message.v1.ServerMessageEvents;
import net.fabricmc.fabric.api.networking.v1.ServerPlayConnectionEvents;
import net.minecraft.commands.CommandSourceStack;
import net.minecraft.commands.Commands;
import net.minecraft.network.chat.ClickEvent;
import net.minecraft.network.chat.Component;
import net.minecraft.network.chat.Style;
import net.minecraft.network.protocol.game.ClientboundSystemChatPacket;
import net.minecraft.server.MinecraftServer;
import net.minecraft.server.level.ServerPlayer;
import net.minecraft.world.level.GameType;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;

import java.net.URI;
import java.net.URLEncoder;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;
import java.nio.charset.StandardCharsets;
import java.time.Duration;
import java.util.ArrayList;
import java.util.Locale;
import java.util.UUID;
import java.util.concurrent.CompletableFuture;
import java.util.concurrent.ConcurrentHashMap;

public class MineGate implements DedicatedServerModInitializer {
	public static final Logger LOG = LoggerFactory.getLogger("minegate");
	private static final Gson GSON = new Gson();

	private enum Verdict { ALLOWED, DENIED, UNAVAILABLE }

	private record Cached(Verdict verdict, long expiresAtMs) {}

	/** An unvalidated player held in place (spectator, frozen, no chat) until they /redeem or time out. */
	private static final class Held {
		final double x, y, z;
		final float yRot, xRot;
		final GameType previousMode;
		final long deadlineMs;
		int failures;
		boolean redeeming;

		Held(ServerPlayer p, GameType previousMode, long deadlineMs) {
			this.x = p.getX(); this.y = p.getY(); this.z = p.getZ();
			this.yRot = p.getYRot(); this.xRot = p.getXRot();
			this.previousMode = previousMode;
			this.deadlineMs = deadlineMs;
		}
	}

	private final ConcurrentHashMap<UUID, Cached> cache = new ConcurrentHashMap<>();
	private final ConcurrentHashMap<UUID, Held> held = new ConcurrentHashMap<>();
	private static MineGate instance;
	private GateConfig config;
	private HttpClient http;

	@Override
	public void onInitializeServer() {
		config = GateConfig.load();
		instance = this;
		http = HttpClient.newBuilder().connectTimeout(Duration.ofMillis(config.timeoutMs)).build();
		if ("change-me".equals(config.apiKey)) {
			LOG.warn("MineGate apiKey is still the default; edit config/minegate.json");
		}

		ServerPlayConnectionEvents.JOIN.register((handler, sender, server) -> check(handler.getPlayer(), server));
		ServerPlayConnectionEvents.DISCONNECT.register((handler, server) -> release(handler.getPlayer()));
		ServerTickEvents.END_SERVER_TICK.register(this::tickHeld);

		// Held players can't talk by chat, /me etc. (unless allowChatWhileHeld). /msg and /teammsg don't fire
		// these events; mixins cover them.
		ServerMessageEvents.ALLOW_CHAT_MESSAGE.register((msg, sender, params) -> config.allowChatWhileHeld || !held.containsKey(sender.getUUID()));
		ServerMessageEvents.ALLOW_COMMAND_MESSAGE.register((msg, source, params) -> {
			ServerPlayer p = source.getPlayer();
			return config.allowChatWhileHeld || p == null || !held.containsKey(p.getUUID());
		});

		CommandRegistrationCallback.EVENT.register((dispatcher, buildContext, selection) ->
			{
				dispatcher.register(Commands.literal("redeem")
					.executes(ctx -> redeemUsage(ctx.getSource()))
					.then(Commands.argument("code", StringArgument.word())
						.executes(ctx -> redeem(ctx.getSource(), StringArgument.getString(ctx, "code")))));
				dispatcher.register(Commands.literal("invite").executes(ctx -> invite(ctx.getSource())));
			});

		LOG.info("MineGate active, gateway = {}", config.gatewayUrl);
	}

	/** True if chat and system messages must not reach this player. Used by the mixins. */
	public static boolean hidesChatFrom(UUID id) {
		return instance != null && !instance.config.allowChatWhileHeld && instance.held.containsKey(id);
	}

	/** True while the player is held, whatever allowChatWhileHeld says. /msg is blocked on this. */
	public static boolean isHeld(UUID id) {
		return instance != null && instance.held.containsKey(id);
	}

	/** Tells a held player that the message they tried to send was dropped. */
	public static void refuseMessage(ServerPlayer player) {
		tell(player, "You can't send messages until you're validated.");
	}

	/** Sends MineGate's own messages, bypassing the filter that hides chat from held players. */
	private static void tell(ServerPlayer player, String text) {
		player.connection.send(new ClientboundSystemChatPacket(Component.literal(text), false));
	}

	// ---------------------------------------------------------------- join check

	private void check(ServerPlayer player, MinecraftServer server) {
		UUID id = player.getUUID();
		if (config.alwaysAllow.stream().anyMatch(s -> s.equalsIgnoreCase(id.toString()))) return;

		Cached c = cache.get(id);
		if (c != null && c.expiresAtMs > System.currentTimeMillis()) {
			enforce(player, server, c.verdict);
			return;
		}
		// Hold the player right away so nothing can happen during the HTTP round trip.
		if (!hold(player, server)) {
			player.connection.disconnect(Component.literal(config.kickMessage));
			return;
		}
		CompletableFuture.supplyAsync(() -> query(id)).thenAccept(v -> {
			long ttl = switch (v) {
				case ALLOWED -> config.allowedCacheSeconds * 1000L;
				case DENIED -> config.deniedCacheSeconds * 1000L;
				case UNAVAILABLE -> 0L;
			};
			if (ttl > 0) cache.put(id, new Cached(v, System.currentTimeMillis() + ttl));
			server.execute(() -> enforce(player, server, v));
		});
	}

	private void enforce(ServerPlayer player, MinecraftServer server, Verdict v) {
		if (player.hasDisconnected()) return;
		switch (v) {
			case ALLOWED -> unhold(player);
			case DENIED -> {
				if (!hold(player, server)) {
					player.connection.disconnect(Component.literal(config.kickMessage));
					return;
				}
				LOG.info("Holding {} ({}): not validated", player.getGameProfile().name(), player.getUUID());
				tell(player, config.kickMessage + " If you have one, open your invite link, accept the terms, then type /redeem <code> here within "
					+ config.quarantineSeconds + " seconds.");
			}
			case UNAVAILABLE -> {
				if (config.failOpen) {
					LOG.warn("Portal unreachable; failOpen=true so admitting {}", player.getGameProfile().name());
					unhold(player);
				} else {
					player.connection.disconnect(Component.literal(config.unavailableMessage));
				}
			}
		}
	}

	// ---------------------------------------------------------------- holding

	/** Returns false if the hold area is full (caller should kick). Idempotent for already-held players. */
	private boolean hold(ServerPlayer player, MinecraftServer server) {
		UUID id = player.getUUID();
		if (held.containsKey(id)) return true;
		if (held.size() >= config.maxQuarantined) return false;
		GameType mode = player.gameMode.getGameModeForPlayer();
		if (mode == GameType.SPECTATOR) mode = server.getDefaultGameType(); // left over from a crash while held
		held.put(id, new Held(player, mode, System.currentTimeMillis() + config.quarantineSeconds * 1000L));
		player.setGameMode(GameType.SPECTATOR); // no interaction, no damage, no pickups
		return true;
	}

	private void unhold(ServerPlayer player) {
		Held h = held.remove(player.getUUID());
		if (h != null) player.setGameMode(h.previousMode);
	}

	/** Called on disconnect, before the player's data is saved, so they aren't left in spectator mode. */
	private void release(ServerPlayer player) {
		unhold(player);
	}

	private void tickHeld(MinecraftServer server) {
		if (held.isEmpty()) return;
		long now = System.currentTimeMillis();
		for (ServerPlayer p : new ArrayList<>(server.getPlayerList().getPlayers())) {
			Held h = held.get(p.getUUID());
			if (h == null) continue;
			if (now > h.deadlineMs) {
				p.connection.disconnect(Component.literal(config.kickMessage));
				continue;
			}
			// Freeze in place (also undoes spectator teleports and noclip movement).
			if (p.distanceToSqr(h.x, h.y, h.z) > 0.0004) {
				p.connection.teleport(h.x, h.y, h.z, h.yRot, h.xRot);
			}
		}
	}

	// ---------------------------------------------------------------- /redeem

	private int redeem(CommandSourceStack source, String code) {
		ServerPlayer player = source.getPlayer();
		if (player == null) {
			source.sendFailure(Component.literal("Players only."));
			return 0;
		}
		Held h = held.get(player.getUUID());
		if (h == null) {
			source.sendSuccess(() -> Component.literal("You're already validated."), false);
			return 1;
		}
		if (h.redeeming) return 0;
		h.redeeming = true;
		MinecraftServer server = source.getServer();
		UUID id = player.getUUID();
		String name = player.getGameProfile().name();
		CompletableFuture.supplyAsync(() -> postRedeem(id, name, code)).thenAccept(r -> server.execute(() -> {
			h.redeeming = false;
			if (player.hasDisconnected()) return;
			if (r.ok) {
				cache.put(id, new Cached(Verdict.ALLOWED, System.currentTimeMillis() + config.allowedCacheSeconds * 1000L));
				unhold(player);
				player.sendSystemMessage(Component.literal("Invite accepted. Welcome!"));
				LOG.info("{} ({}) redeemed an invite", name, id);
			} else {
				h.failures++;
				if (h.failures >= config.maxRedeemAttempts) {
					player.connection.disconnect(Component.literal(config.kickMessage));
				} else {
					tell(player, r.error);
				}
			}
		}));
		return 1;
	}

	private int redeemUsage(CommandSourceStack source) {
		ServerPlayer player = source.getPlayer();
		if (player != null) tell(player, "Usage: /redeem <code>");
		return 0;
	}

	private record RedeemResult(boolean ok, String error) {}

	private RedeemResult postRedeem(UUID id, String name, String code) {
		try {
			JsonObject body = new JsonObject();
			body.addProperty("uuid", id.toString().replace("-", ""));
			body.addProperty("name", name);
			body.addProperty("code", code);
			HttpRequest req = HttpRequest.newBuilder(URI.create(base() + "/api/redeem"))
				.timeout(Duration.ofMillis(config.timeoutMs))
				.header("Authorization", "Bearer " + config.apiKey)
				.header("Content-Type", "application/json")
				.POST(HttpRequest.BodyPublishers.ofString(body.toString())).build();
			HttpResponse<String> res = http.send(req, HttpResponse.BodyHandlers.ofString());
			if (res.statusCode() == 401) {
				LOG.error("Portal rejected apiKey");
				return new RedeemResult(false, "Server misconfigured; tell the admin.");
			}
			JsonObject json = GSON.fromJson(res.body(), JsonObject.class);
			if (json != null && json.has("ok") && json.get("ok").getAsBoolean()) return new RedeemResult(true, null);
			String err = json != null && json.has("error") ? json.get("error").getAsString() : "Redeem failed.";
			return new RedeemResult(false, err);
		} catch (InterruptedException e) {
			Thread.currentThread().interrupt();
			return new RedeemResult(false, "Interrupted; try again.");
		} catch (Exception e) {
			LOG.error("Redeem request failed: {}", e.toString());
			return new RedeemResult(false, "Could not reach the invite portal; try again.");
		}
	}

	// ---------------------------------------------------------------- /invite

	private final ConcurrentHashMap<UUID, Boolean> inviting = new ConcurrentHashMap<>();

	private int invite(CommandSourceStack source) {
		ServerPlayer player = source.getPlayer();
		if (player == null) {
			source.sendFailure(Component.literal("Players only."));
			return 0;
		}
		if (held.containsKey(player.getUUID())) {
			tell(player, "You need to be validated before you can invite others.");
			return 0;
		}
		UUID id = player.getUUID();
		if (inviting.putIfAbsent(id, Boolean.TRUE) != null) return 0;
		MinecraftServer server = source.getServer();
		CompletableFuture.supplyAsync(() -> postInvite(id)).thenAccept(r -> server.execute(() -> {
			inviting.remove(id);
			if (player.hasDisconnected()) return;
			if (r.ok) {
				player.sendSystemMessage(Component.literal("Invite link (single use, valid " + r.days + " days; click to open):"));
				player.sendSystemMessage(Component.literal(r.url).withStyle(Style.EMPTY
					.withClickEvent(new ClickEvent.OpenUrl(URI.create(r.url))).withUnderlined(true)));
				LOG.info("{} ({}) created an invite", player.getGameProfile().name(), id);
			} else {
				player.sendSystemMessage(Component.literal(r.error));
			}
		}));
		return 1;
	}

	private record InviteResult(boolean ok, String url, int days, String error) {}

	private InviteResult postInvite(UUID id) {
		try {
			JsonObject body = new JsonObject();
			body.addProperty("uuid", id.toString().replace("-", ""));
			HttpRequest req = HttpRequest.newBuilder(URI.create(base() + "/api/invite"))
				.timeout(Duration.ofMillis(config.timeoutMs))
				.header("Authorization", "Bearer " + config.apiKey)
				.header("Content-Type", "application/json")
				.POST(HttpRequest.BodyPublishers.ofString(body.toString())).build();
			HttpResponse<String> res = http.send(req, HttpResponse.BodyHandlers.ofString());
			if (res.statusCode() == 401) {
				LOG.error("Portal rejected apiKey");
				return new InviteResult(false, null, 0, "Server misconfigured; tell the admin.");
			}
			JsonObject json = GSON.fromJson(res.body(), JsonObject.class);
			if (json != null && json.has("ok") && json.get("ok").getAsBoolean())
				return new InviteResult(true, json.get("url").getAsString(), json.has("days") ? json.get("days").getAsInt() : 0, null);
			String err = json != null && json.has("error") ? json.get("error").getAsString() : "Could not create an invite.";
			return new InviteResult(false, null, 0, err);
		} catch (InterruptedException e) {
			Thread.currentThread().interrupt();
			return new InviteResult(false, null, 0, "Interrupted; try again.");
		} catch (Exception e) {
			LOG.error("Invite request failed: {}", e.toString());
			return new InviteResult(false, null, 0, "Could not reach the invite portal; try again.");
		}
	}

	// ---------------------------------------------------------------- portal check

	private String base() {
		return config.gatewayUrl.replaceAll("/+$", "");
	}

	private Verdict query(UUID id) {
		try {
			String uuid = id.toString().replace("-", "").toLowerCase(Locale.ROOT);
			HttpRequest req = HttpRequest.newBuilder(URI.create(base() + "/api/verify/" + URLEncoder.encode(uuid, StandardCharsets.UTF_8)))
				.timeout(Duration.ofMillis(config.timeoutMs))
				.header("Authorization", "Bearer " + config.apiKey)
				.GET().build();
			HttpResponse<String> res = http.send(req, HttpResponse.BodyHandlers.ofString());
			if (res.statusCode() != 200) {
				LOG.error("Portal returned HTTP {} (check apiKey)", res.statusCode());
				return Verdict.UNAVAILABLE;
			}
			return res.body().replaceAll("\\s", "").contains("\"allowed\":true") ? Verdict.ALLOWED : Verdict.DENIED;
		} catch (InterruptedException e) {
			Thread.currentThread().interrupt();
			return Verdict.UNAVAILABLE;
		} catch (Exception e) {
			LOG.error("Portal check failed: {}", e.toString());
			return Verdict.UNAVAILABLE;
		}
	}
}
