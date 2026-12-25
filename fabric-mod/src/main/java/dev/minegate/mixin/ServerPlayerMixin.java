package dev.minegate.mixin;

import dev.minegate.MineGate;
import net.minecraft.network.chat.Component;
import net.minecraft.server.level.ServerPlayer;
import org.spongepowered.asm.mixin.Mixin;
import org.spongepowered.asm.mixin.injection.At;
import org.spongepowered.asm.mixin.injection.Inject;
import org.spongepowered.asm.mixin.injection.callback.CallbackInfo;

/** Hides system messages (joins, deaths, advancements, /tellraw etc.) from held players. */
@Mixin(ServerPlayer.class)
abstract class ServerPlayerMixin {
	@Inject(method = "sendSystemMessage(Lnet/minecraft/network/chat/Component;Z)V", at = @At("HEAD"), cancellable = true)
	private void minegate$hideSystemMessage(Component message, boolean overlay, CallbackInfo ci) {
		if (!overlay && MineGate.hidesChatFrom(((ServerPlayer) (Object) this).getUUID())) ci.cancel();
	}
}
