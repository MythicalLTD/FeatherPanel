using System.Net;
using FeatherCli.Installer.Services;

namespace FeatherCli.Tests;

public class DatabaseHostTests
{
    [Theory]
    [InlineData("10.0.0.5:3306->3306/tcp", 3306, "10.0.0.5", 3306)]
    [InlineData("0.0.0.0:5433->5432/tcp, [::]:5433->5432/tcp", 5432, "0.0.0.0", 5433)]
    [InlineData("127.0.0.1:8124->8123/tcp, 9000/tcp", 8123, "127.0.0.1", 8124)]
    [InlineData("", 6379, null, null)]
    public void Ports(string ports, int containerPort, string? bind, int? hostPort)
    {
        var (b, p) = DatabaseHostService.ParsePorts(ports, containerPort);
        Assert.Equal(bind, b);
        Assert.Equal(hostPort, p);
    }

    [Fact]
    public void ListKeepsKnownEnginesInOrder()
    {
        var output = "featherdb-redis\trunning\tUp 2 hours\tredis:7\tredis\t0.0.0.0:6379->6379/tcp\n" +
                     "featherdb-mariadb\texited\tExited (1)\tmariadb:11\tmariadb\t\n" +
                     "other\trunning\tUp\tx\tsomething\t\n";
        var list = DatabaseHostService.ParseList(output);
        Assert.Equal(new[] { "mariadb", "redis" }, list.Select(h => h.Engine.Id));
        Assert.False(list[0].Running);
        Assert.Equal(6379, list[1].HostPort);
    }

    [Fact]
    public void EnvKeepsEqualsInValues()
    {
        var env = DatabaseHostService.ParseEnv("PATH=/usr/bin\nPOSTGRES_PASSWORD=a=b\n\nPOSTGRES_USER=featherworker\n");
        Assert.Equal("a=b", env["POSTGRES_PASSWORD"]);
        Assert.Equal("featherworker", env["POSTGRES_USER"]);
    }

    [Fact]
    public void EveryEngineStoresItsPassword()
    {
        foreach (var e in DatabaseHostService.Engines)
        {
            var env = DatabaseHostService.Environment(e, "pw").ToDictionary(x => x.Key, x => x.Value);
            Assert.Equal("pw", env[e.PasswordEnv]);
            if (e.UserEnv.Length > 0) Assert.Equal(e.DefaultUser, env[e.UserEnv]);
            Assert.DoesNotContain("pw", DatabaseHostService.ReadyScript(e));
        }
    }

    [Theory]
    [InlineData("10.1.2.3", true)]
    [InlineData("172.20.0.1", true)]
    [InlineData("172.32.0.1", false)]
    [InlineData("192.168.1.10", true)]
    [InlineData("100.100.1.1", true)]
    [InlineData("8.8.8.8", false)]
    public void PrivateRanges(string ip, bool expected) => Assert.Equal(expected, DatabaseHostService.IsPrivate(IPAddress.Parse(ip)));

    [Fact]
    public void PasswordsAreAlphanumeric()
    {
        var p = DatabaseHostService.Password(40);
        Assert.Equal(40, p.Length);
        Assert.All(p, c => Assert.True(char.IsLetterOrDigit(c)));
        Assert.NotEqual(p, DatabaseHostService.Password(40));
    }
}
