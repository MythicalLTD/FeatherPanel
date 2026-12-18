using System.Diagnostics;
using System.Text;
using System.Text.RegularExpressions;
using FeatherCli.Installer.Core;

namespace FeatherCli.Installer.Ui;

/// <summary>A mouse event in 0-based screen cells. Wheel events have <see cref="Wheel"/> set to -1 (up) or 1 (down).</summary>
public readonly record struct MouseEvent(int X, int Y, bool Press, int Button, int Wheel, bool Motion = false)
{
    public bool LeftClick => Press && Button == 0 && Wheel == 0 && !Motion;
}

/// <summary>
/// Keyboard and mouse input for the TUI and the prompts. Mouse reporting uses xterm SGR mode (1000 + 1006):
/// the terminal sends ESC [ &lt; b ; x ; y M|m, which Console.ReadKey hands over as Escape followed by plain
/// characters; those are put back together here. A lone Escape (the key) stays an Escape.
/// Set FEATHERCLI_NO_MOUSE=1 to keep the terminal's own text selection.
/// </summary>
public static partial class TermInput
{
    private static readonly Queue<ConsoleKeyInfo> Pending = new();

    public static bool MouseEnabled { get; private set; }
    /// <summary>True while pointer movement is reported too (mode 1003), for hover highlights.</summary>
    public static bool MotionEnabled { get; private set; }

    [GeneratedRegex(@"^\[<(\d+);(\d+);(\d+)([Mm])$")]
    private static partial Regex SgrMouse();

    private static readonly Stack<object> Returned = new();

    public static bool Available => Returned.Count > 0 || Pending.Count > 0 || Console.KeyAvailable;

    /// <summary>Puts an event back so the next <see cref="Read"/> returns it (used when coalescing pointer movement).</summary>
    public static void PushBack(object input) => Returned.Push(input);

    /// <param name="motion">Also report pointer movement without a button pressed (hover). Only the dashboard asks for it.</param>
    public static void EnableMouse(bool motion = false)
    {
        if (Environment.GetEnvironmentVariable("FEATHERCLI_NO_MOUSE") == "1" || Console.IsOutputRedirected) return;
        if (!MouseEnabled) Console.Write("\u001b[?1000h\u001b[?1006h");
        if (motion && !MotionEnabled) Console.Write("\u001b[?1003h");
        MouseEnabled = true;
        MotionEnabled |= motion;
    }

    public static void DisableMouse()
    {
        if (MotionEnabled) Console.Write("\u001b[?1003l");
        if (MouseEnabled) Console.Write("\u001b[?1000l\u001b[?1006l");
        MouseEnabled = MotionEnabled = false;
    }

    /// <summary>Blocks for the next key or mouse event; returns a <see cref="ConsoleKeyInfo"/> or a <see cref="MouseEvent"/>.</summary>
    /// <summary>FEATHERCLI_DEBUG_KEYS=1 writes every key as .NET sees it to install.log, for keys that don't type.</summary>
    private static readonly bool DebugKeys = Environment.GetEnvironmentVariable("FEATHERCLI_DEBUG_KEYS") == "1";

    public static object Read()
    {
        if (Returned.Count > 0) return Returned.Pop();
        if (Pending.Count > 0) return Pending.Dequeue();
        var result = ReadOne();
        if (DebugKeys && result is ConsoleKeyInfo k)
            InstallLog.Info($"key: Key={k.Key} KeyChar=U+{(int)k.KeyChar:X4}{(char.IsControl(k.KeyChar) ? "" : $" '{k.KeyChar}'")} Modifiers={k.Modifiers}");
        return result;
    }

    /// <summary>Returned for input that means nothing here (media keys, unknown escape sequences). Every handler ignores it.</summary>
    public static readonly ConsoleKeyInfo Ignored = new('\0', 0, false, false, false);

    public static bool IsIgnored(ConsoleKeyInfo key) => key.Key == 0 && key.KeyChar == '\0';

    private static object ReadOne()
    {
        var first = Console.ReadKey(intercept: true);
        if (first.Key != ConsoleKey.Escape) return first;

        // The rest of an escape sequence is already buffered; a real Esc press has nothing behind it.
        var next = ReadWithin(30);
        if (next == null) return first;
        var c = next.Value.KeyChar;
        if (c != '[' && c != 'O')
        {
            // Esc + one printable character is Alt (or AltGr sent as Alt) plus that character: type it.
            if (!char.IsControl(c)) return new ConsoleKeyInfo(c, next.Value.Key, next.Value.Modifiers.HasFlag(ConsoleModifiers.Shift), alt: true, control: false);
            Pending.Enqueue(next.Value);
            return first;
        }

        // CSI (Esc [ params final) or SS3 (Esc O x). .NET already turned the ones it knows (arrows, F-keys, Home…)
        // into keys, so what arrives here is either a mouse report or something like a media or vendor key.
        // Those are read to their end and dropped: as loose characters they used to look like Esc + typing, and Esc
        // on the sidebar quits the control center.
        var text = new StringBuilder().Append(c);
        if (c == 'O')
        {
            ReadWithin(30);
            return Ignored;
        }
        while (text.Length < 32 && ReadWithin(30) is { } k)
        {
            text.Append(k.KeyChar);
            if (k.KeyChar is >= '@' and <= '~') break; // final byte
        }
        var m = SgrMouse().Match(text.ToString());
        if (!m.Success) return Ignored;
        var b = int.Parse(m.Groups[1].Value);
        var x = int.Parse(m.Groups[2].Value) - 1;
        var y = int.Parse(m.Groups[3].Value) - 1;
        var press = m.Groups[4].Value == "M";
        var wheel = (b & 64) != 0 ? ((b & 1) == 0 ? -1 : 1) : 0;
        return new MouseEvent(x, y, press, b & 3, wheel, Motion: (b & 32) != 0);
    }

    private static ConsoleKeyInfo? ReadWithin(int milliseconds)
    {
        var timer = Stopwatch.StartNew();
        while (!Console.KeyAvailable)
        {
            if (timer.ElapsedMilliseconds >= milliseconds) return null;
            Thread.Sleep(2);
        }
        return Console.ReadKey(intercept: true);
    }
}
