<?php

declare(strict_types=1);

/**
 * @package       UPS
 * @file          UpsLib.php
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 * @version       1.03
 */

namespace UPS;

/**
 * Namen der Eigenschaften, die alle Module der Library haben.
 */
class Property
{
    public const Host = 'Host';
    public const Port = 'Port';
    public const Interval = 'Interval';
    public const Timeout = 'Timeout';
    public const NominalPower = 'NominalPower';
    public const ShowDeviceInfo = 'ShowDeviceInfo';
    public const ShowSettings = 'ShowSettings';
}

/**
 * Namen der Timer.
 */
class Timer
{
    public const RequestState = 'RequestState';
}

/**
 * Statuscodes der Instanzen.
 */
class ModuleState
{
    public const Active = 102; // IS_ACTIVE
    public const Inactive = 104; // IS_INACTIVE
    public const Standby = 106; // IS_STANDBY
    public const NotReachable = 201; // IS_EBASE + 1
    public const IncompleteAnswer = 202; // IS_EBASE + 2
    public const UnknownUps = 203; // IS_EBASE + 3
    public const NoCommunity = 204; // IS_EBASE + 4
}

/**
 * Idents der Statusvariablen, die nicht direkt einem Feld bzw. einer Variable des Dienstes entsprechen.
 */
class Variable
{
    public const Status = 'STATUS';
    public const Online = 'Online';
    public const OnBattery = 'OnBattery';
    public const BatteryLow = 'BatteryLow';
    public const ReplaceBattery = 'ReplaceBattery';
    public const Overload = 'Overload';
    public const UpsConnection = 'UpsConnection';
    public const Power = 'Power';
    public const LastEvent = 'LastEvent';
    public const LastEventTime = 'LastEventTime';

    /**
     * Wert von STATUS, solange es keine aktuellen Daten der USV gibt.
     * Das Wort stammt von apcupsd; NUT kennt keinen entsprechenden Wert für `ups.status`.
     */
    public const CommLost = 'COMMLOST';

    /** Positionen: Zustände ab 1, Felder ab 10, letztes Ereignis am Ende. */
    public const FirstFieldPosition = 10;
    public const PowerPosition = 14;
    public const LastEventPosition = 200;

    /** Die Zustände der USV, die jedes Modul als Wahrheitswert führt. */
    public const States = [self::Online, self::OnBattery, self::BatteryLow, self::ReplaceBattery, self::Overload];
}

/**
 * Rollen der Messwerte in der Kachel. Jedes Modul ordnet ihnen seine Idents zu.
 */
class Role
{
    public const Charge = 'charge';
    public const Load = 'load';
    public const Runtime = 'runtime';
    public const Power = 'power';
}

/**
 * Art eines Feldes: bestimmt Variablentyp, Umwandlung und Darstellung.
 */
class Kind
{
    public const Volt = 'Volt';
    public const Ampere = 'Ampere';
    public const Hertz = 'Hertz';
    public const Percent = 'Percent';
    public const Watt = 'Watt';
    public const VoltAmpere = 'VoltAmpere';
    /** Zeitspanne in Sekunden (ganzzahlig), Darstellung Dauer; die Kachel zeigt sie in den Graphen in Minuten. */
    public const Duration = 'Duration';
    public const Celsius = 'Celsius';
    public const Count = 'Count';
    public const Flags = 'Flags';
    public const Text = 'Text';
    public const Time = 'Time';

    /** Arten mit Gleitkommawert: Art => [Suffix, Nachkommastellen] */
    public const Float = [
        self::Volt       => [' V', 1],
        self::Ampere     => [' A', 1],
        self::Hertz      => [' Hz', 1],
        self::Percent    => [' %', 1],
        self::Watt       => [' W', 0],
        self::VoltAmpere => [' VA', 0],
        self::Celsius    => [' °C', 1]
    ];

    /** Arten mit ganzzahligem Wert: Art => Suffix */
    public const Integer = [
        self::Count   => '',
        self::Flags   => ''
    ];
}
