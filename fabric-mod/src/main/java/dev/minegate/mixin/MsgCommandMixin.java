package dev.minegate.mixin;

import dev.minegate.MineGate;
import net.minecraft.commands.CommandSourceStack;
import net.minecraft.network.chat.PlayerChatMessage;
import net.minecraft.server.commands.MsgCommand;
import net.minecraft.server.level.ServerPlayer;
import org.spongepowered.asm.mixin.Mixin;
import org.spongepowered.asm.mixin.injection.At;
import org.spongepowered.asm.mixin.injection.Inject;
import org.spongepowered.asm.mixin.injection.callback.CallbackInfo;

import java.util.Collection;

/** Stops held players sending /msg (/tell, /w), even if allowChatWhileHeld is on. */
@Mixin(MsgCommand.class)
abstract class MsgCommandMixin {
	@Inject(method = "sendMessage", at = @At("HEAD"), cancellable = true)
	private static void minegate$blockHeld(CommandSourceStack source, Collection<ServerPlayer> targets, PlayerChatMessage message, CallbackInfo ci) {
		ServerPlayer sender = source.getPlayer();
		if (sender == null || !MineGate.isHeld(sender.getUUID())) return;
		MineGate.refuseMessage(sender);
		ci.cancel();
	}
}
