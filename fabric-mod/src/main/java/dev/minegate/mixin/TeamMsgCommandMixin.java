package dev.minegate.mixin;

import dev.minegate.MineGate;
import net.minecraft.commands.CommandSourceStack;
import net.minecraft.network.chat.PlayerChatMessage;
import net.minecraft.server.commands.TeamMsgCommand;
import net.minecraft.server.level.ServerPlayer;
import net.minecraft.world.entity.Entity;
import net.minecraft.world.scores.PlayerTeam;
import org.spongepowered.asm.mixin.Mixin;
import org.spongepowered.asm.mixin.injection.At;
import org.spongepowered.asm.mixin.injection.Inject;
import org.spongepowered.asm.mixin.injection.callback.CallbackInfo;

import java.util.List;

/** Stops held players sending /teammsg (/tm), unless allowChatWhileHeld is on. */
@Mixin(TeamMsgCommand.class)
abstract class TeamMsgCommandMixin {
	@Inject(method = "sendMessage", at = @At("HEAD"), cancellable = true)
	private static void minegate$blockHeld(CommandSourceStack source, Entity entity, PlayerTeam team, List<ServerPlayer> targets, PlayerChatMessage message, CallbackInfo ci) {
		ServerPlayer sender = source.getPlayer();
		if (sender == null || !MineGate.hidesChatFrom(sender.getUUID())) return;
		MineGate.refuseMessage(sender);
		ci.cancel();
	}
}
