using System.Diagnostics;
using System.Text;
using System.Text.RegularExpressions;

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
    public static object Read()
    {
        if (Returned.Count > 0) return Returned.Pop();
        if (Pending.Count > 0) return Pending.Dequeue();
        var first = Console.ReadKey(intercept: true);
        if (first.Key != ConsoleKey.Escape) return first;

        // The rest of an escape sequence is already buffered; a real Esc press has nothing behind it.
        var consumed = new List<ConsoleKeyInfo>();
        var text = new StringBuilder();
        var timer = Stopwatch.StartNew();
        while (text.Length < 24 && timer.ElapsedMilliseconds < 30)
        {
            if (!Console.KeyAvailable)
            {
                Thread.Sleep(2);
                continue;
            }
            var k = Console.ReadKey(intercept: true);
            consumed.Add(k);
            text.Append(k.KeyChar);
            if (text.Length == 1 && k.KeyChar != '[') break;
            if (text.Length == 2 && k.KeyChar != '<') break;
            if (k.KeyChar is 'M' or 'm') break;
        }

        var m = SgrMouse().Match(text.ToString());
        if (!m.Success)
        {
            foreach (var k in consumed) Pending.Enqueue(k);
            return first;
        }
        var b = int.Parse(m.Groups[1].Value);
        var x = int.Parse(m.Groups[2].Value) - 1;
        var y = int.Parse(m.Groups[3].Value) - 1;
        var press = m.Groups[4].Value == "M";
        var wheel = (b & 64) != 0 ? ((b & 1) == 0 ? -1 : 1) : 0;
        return new MouseEvent(x, y, press, b & 3, wheel, Motion: (b & 32) != 0);
    }
}
