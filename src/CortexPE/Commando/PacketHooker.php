<?php

/***
 *    ___                                          _
 *   / __\___  _ __ ___  _ __ ___   __ _ _ __   __| | ___
 *  / /  / _ \| '_ ` _ \| '_ ` _ \ / _` | '_ \ / _` |/ _ \
 * / /__| (_) | | | | | | | | | | | (_| | | | | (_| | (_) |
 * \____/\___/|_| |_| |_|_| |_| |_|\__,_|_| |_|\__,_|\___/
 *
 * Commando - A Command Framework virion for PocketMine-MP
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * Written by @CortexPE <https://CortexPE.xyz>
 *
 */
declare(strict_types=1);

namespace CortexPE\Commando;


use CortexPE\Commando\exception\HookAlreadyRegistered;
use CortexPE\Commando\store\SoftEnumStore;
use CortexPE\Commando\traits\IArgumentable;
use pocketmine\command\CommandSender;
use pocketmine\event\Listener;
use pocketmine\event\server\DataPacketSendEvent;
use pocketmine\network\mcpe\protocol\AvailableCommandsPacket;
use pocketmine\network\mcpe\protocol\serializer\AvailableCommandsPacketAssembler;
use pocketmine\network\mcpe\protocol\serializer\AvailableCommandsPacketDisassembler;
use pocketmine\network\mcpe\protocol\types\command\CommandHardEnum;
use pocketmine\network\mcpe\protocol\types\command\CommandOverload;
use pocketmine\network\mcpe\protocol\types\command\CommandParameter;
use pocketmine\network\mcpe\protocol\types\command\CommandSoftEnum;
use pocketmine\plugin\Plugin;
use pocketmine\Server;
use function count;
use function array_values;
use function spl_object_id;

class PacketHooker implements Listener {
	/** @var bool */
	private static bool $isRegistered = false;

	public static function isRegistered(): bool {
		return self::$isRegistered;
	}

	public static function register(Plugin $registrant): void {
		if(self::$isRegistered) {
			throw new HookAlreadyRegistered("Event listener is already registered by another plugin.");
		}

		Server::getInstance()->getPluginManager()->registerEvents(new self(), $registrant);
		self::$isRegistered = true;
	}

	public function onDataPacketSend(DataPacketSendEvent $event) : void{
		$targets = $event->getTargets();
		if(count($targets) !== 1){
			return;
		}
		$player = array_values($targets)[0]->getPlayer();
		if($player === null){
			return;
		}

		$packets = $event->getPackets();
		$modified = false;
		foreach($packets as $index => $packet){
			if(!$packet instanceof AvailableCommandsPacket){
				continue;
			}
			$disassembled = AvailableCommandsPacketDisassembler::disassemble($packet);
			$commandDataList = $disassembled->commandData;
			foreach($commandDataList as $commandData) {
				$cmd = Server::getInstance()->getCommandMap()->getCommand($commandData->getName());
				if($cmd instanceof BaseCommand) {
					foreach($cmd->getConstraints() as $constraint){
						if(!$constraint->isVisibleTo($player)){
							continue 2;
						}
					}
					$commandData->overloads = self::generateOverloads($player, $cmd);
				}

			}
			//TODO: passing all soft enums here is probably not necessary? they should be referenced by the command parameters already
			$packets[$index] = AvailableCommandsPacketAssembler::assemble($commandDataList, [], array_values(SoftEnumStore::getEnums()));
			$modified = true;
		}

		if($modified){
			$event->setPackets($packets);
		}
	}

	/**
	 * @param CommandSender $cs
	 * @param BaseCommand $command
	 *
	 * @return list<CommandOverload>
	 */
	private static function generateOverloads(CommandSender $cs, BaseCommand $command): array {
		$overloads = [];

		foreach($command->getSubCommands() as $label => $subCommand) {
			if(!$subCommand->testPermissionSilent($cs) || $subCommand->getName() !== $label){ // hide aliases
				continue;
			}
			foreach($subCommand->getConstraints() as $constraint){
				if(!$constraint->isVisibleTo($cs)){
					continue 2;
				}
			}

			$scParam = CommandParameter::enum(
				$label,
				new CommandHardEnum($label, [$label]),
				0,
				optional: false
			);
			$overloadList = self::generateOverloadList($subCommand);
			if(!empty($overloadList)){
				foreach($overloadList as $overload) {
					$overloads[] = new CommandOverload(false, [$scParam, ...$overload->getParameters()]);
				}
			} else {
				$overloads[] = new CommandOverload(false, [$scParam]);
			}
		}

		foreach(self::generateOverloadList($command) as $overload) {
			$overloads[] = $overload;
		}

		return $overloads;
	}

	/**
	 * @param IArgumentable $argumentable
	 *
	 * @return list<CommandOverload>
	 */
	private static function generateOverloadList(IArgumentable $argumentable): array {
		$input = $argumentable->getArgumentList();
		$combinations = [];
		$outputLength = array_product(array_map("count", $input));
		$indexes = [];
		foreach($input as $k => $charList){
			$indexes[$k] = 0;
		}
		do {
			/** @var CommandParameter[] $set */
			$set = [];
			foreach($indexes as $k => $index){
				$param = $set[$k] = clone $input[$k][$index]->getNetworkParameterData();

				if($param->enum instanceof CommandSoftEnum){
					$param->enum = SoftEnumStore::getEnumByName($param->enum->getName()) ?? $param->enum;
				}
				if($param->enum instanceof CommandHardEnum && $param->enum->getName() === ""){
					//TODO: This hack is not needed on PM's account as of 5.36.0, but since enums are initialised
					//with an empty name in StringEnumArgument (and I don't know why), it's best to preserve the
					//original behaviour
					$param->enum = new CommandHardEnum(
						"enum#" . spl_object_id($param->enum),
						$param->enum->getValues()
					);
				}
			}
			$combinations[] = new CommandOverload(false, $set);

			foreach($indexes as $k => $v){
				$indexes[$k]++;
				$lim = count($input[$k]);
				if($indexes[$k] >= $lim){
					$indexes[$k] = 0;
					continue;
				}
				break;
			}
		} while(count($combinations) !== $outputLength);

		return $combinations;
	}
}
