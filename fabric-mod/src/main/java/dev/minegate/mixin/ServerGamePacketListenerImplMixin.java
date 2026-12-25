package dev.minegate.mixin;

import dev.minegate.MineGate;
import net.minecraft.network.chat.ChatType;
import net.minecraft.network.chat.Component;
import net.minecraft.network.chat.PlayerChatMessage;
import net.minecraft.server.level.ServerPlayer;
import net.minecraft.server.network.ServerGamePacketListenerImpl;
import org.spongepowered.asm.mixin.Mixin;
import org.spongepowered.asm.mixin.Shadow;
import org.spongepowered.asm.mixin.Unique;
import org.spongepowered.asm.mixin.injection.At;
import org.spongepowered.asm.mixin.injection.Inject;
import org.spongepowered.asm.mixin.injection.callback.CallbackInfo;

/**
 * Hides player chat from held players, and /msg whispers even if allowChatWhileHeld is on. Cancels before the message is indexed and tracked: dropping the
 * packet later would leave a gap in the chat index, which makes the client disconnect.
 */
@Mixin(ServerGamePacketListenerImpl.class)
abstract class ServerGamePacketListenerImplMixin {
	@Shadow public ServerPlayer player;

	@Inject(method = "sendPlayerChatMessage", at = @At("HEAD"), cancellable = true)
	private void minegate$hidePlayerChat(PlayerChatMessage message, ChatType.Bound type, CallbackInfo ci) {
		if (minegate$hides(type)) ci.cancel();
	}

	@Inject(method = "sendDisguisedChatMessage", at = @At("HEAD"), cancellable = true)
	private void minegate$hideDisguisedChat(Component message, ChatType.Bound type, CallbackInfo ci) {
		if (minegate$hides(type)) ci.cancel();
	}

	@Unique
	private boolean minegate$hides(ChatType.Bound type) {
		if (type.chatType().is(ChatType.MSG_COMMAND_INCOMING)) return MineGate.isHeld(player.getUUID());
		return MineGate.hidesChatFrom(player.getUUID());
	}
}
