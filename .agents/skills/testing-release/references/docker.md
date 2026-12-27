# 本机用 Docker 跑门禁

本机没有 PHP 与 Composer 时用 Docker。容器用的是同一台机器，同样一次只跑一个模块、绝对禁止全量单测（见 `AGENTS.md`「分开跑，禁止全量」），测试通过后再跑格式与静态检查。下面的命令在仓库根执行；PowerShell 直接用 `${PWD}`，Git Bash 里在命令前加 `MSYS_NO_PATHCONV=1`，挂载路径用 `$(pwd -W)`。

## 官方镜像

```powershell
docker run --rm -v "${PWD}:/app" -w /app composer:2 install
docker run --rm -v "${PWD}:/app" -w /app php:8.3-cli php scripts/test.php <模块>
docker run --rm -v "${PWD}:/app" -w /app php:8.3-cli vendor/bin/phpcs
docker run --rm -v "${PWD}:/app" -w /app php:8.3-cli vendor/bin/phpstan analyse --memory-limit=1G
```

- 把镜像换成 `php:8.4-cli` 再跑一遍。`composer.json` 把依赖解析的平台锁在 PHP 8.3.0，同一份 `vendor/` 在 8.3 与 8.4 上都能运行。
- 官方 PHP 镜像里没有 .NET：跑 `php scripts/test.php Plugin` 用下面的本地镜像，或给 `docker run` 加 `-e XIHAN_CONFORMANCE_REQUIRED=0` 跳过一致性测试（跳过不算验证过）。
- 官方镜像不带 pcntl：`docker-php-ext-install pcntl` 之后才能跑 SIGTERM 的用例。
- amphp/socket 要的 openssl 与 amphp/http 间接要的 mbstring 在官方的 `php:8.3-cli` 镜像里都有。

## 带 .NET、protoc 与 pcntl 的本地镜像

本机建过 `xihan-sdk-php` 镜像，先 `docker image ls xihan-sdk-php` 核实：

| 标签 | 内容 |
| --- | --- |
| `8.3`、`8.4` | 官方 `php:<版本>-cli` 加 git、unzip、.NET SDK、protoc、composer，没有 pcntl |
| `8.3-pcntl`、`8.4-pcntl` | 上面的镜像加 pcntl |

常用组合是 `xihan-sdk-php:8.3`（没有 pcntl，SIGTERM 用例跳过）与 `xihan-sdk-php:8.4-pcntl`（SIGTERM 用例真正运行），两个都跑一遍。`xihan` 命令的包缓存在命名卷 `xihan-nuget`，容器之间复用。

```bash
# Git Bash，在仓库根
MSYS_NO_PATHCONV=1 docker run --rm -v "$(pwd -W):/app" -v xihan-nuget:/root/.nuget -w /app \
  xihan-sdk-php:8.3 sh -c 'dotnet tool restore && composer test <模块> && composer validate --no-interaction && composer check'
MSYS_NO_PATHCONV=1 docker run --rm -v "$(pwd -W):/app" -v xihan-nuget:/root/.nuget -w /app \
  xihan-sdk-php:8.4-pcntl sh -c 'dotnet tool restore && composer test <模块> && composer validate --no-interaction && composer check'
```

打印 PHP 版本与是否有 pcntl，确认跑在预期的环境里：

```bash
php -r 'echo PHP_VERSION, " pcntl=", extension_loaded("pcntl") ? "yes" : "no", PHP_EOL;'
```

镜像丢了就重建。基础镜像（`PHP` 取 `8.3` 或 `8.4`；`PROTOC_VERSION` 等于 `scripts/generate-plugin-protocol.php` 的 `$protocVersion`）：

```dockerfile
ARG PHP=8.3
FROM php:${PHP}-cli
ARG PROTOC_VERSION
RUN apt-get update && apt-get install -y --no-install-recommends unzip git libicu-dev && rm -rf /var/lib/apt/lists/*
RUN curl -fsSL -o /tmp/protoc.zip https://github.com/protocolbuffers/protobuf/releases/download/v${PROTOC_VERSION}/protoc-${PROTOC_VERSION}-linux-x86_64.zip \
    && unzip -q /tmp/protoc.zip -d /usr/local/protoc && rm /tmp/protoc.zip
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY --from=mcr.microsoft.com/dotnet/sdk:10.0 /usr/share/dotnet /usr/share/dotnet
RUN ln -s /usr/share/dotnet/dotnet /usr/local/bin/dotnet
ENV PATH=/usr/local/protoc/bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin \
    DOTNET_NOLOGO=1
```

带 pcntl 的一层：

```dockerfile
ARG BASE=xihan-sdk-php:8.3
FROM ${BASE}
RUN docker-php-ext-install pcntl
```

```bash
docker build -t xihan-sdk-php:8.3 --build-arg PHP=8.3 --build-arg PROTOC_VERSION=<版本> -f <基础镜像的 Dockerfile> <空目录>
docker build -t xihan-sdk-php:8.3-pcntl --build-arg BASE=xihan-sdk-php:8.3 -f <pcntl 的 Dockerfile> <空目录>
```

Dockerfile 放在 scratchpad 之类的临时目录，不提交进仓库。

## 在容器里核对协议代码

```bash
MSYS_NO_PATHCONV=1 docker run --rm -v "$(pwd -W):/app" -w /app xihan-sdk-php:8.3 php scripts/generate-plugin-protocol.php
git status --short src/Plugin/Protocol    # 在宿主机上看：有改动或多出文件就是不一致
```

## 手动跑黑盒核对

排查单个用例时在容器里照 `ConformanceTest` 的做法手动跑：

```sh
#!/bin/sh
# 把 echo 放进临时目录，生成启动脚本，运行 xihan plugin verify；额外参数（如 --case stdin）原样传给它
set -e
cd /app
dir=$(mktemp -d)
cp examples/echo/xihan.manifest.json "$dir/xihan.manifest.json"
printf '#!/bin/sh\nexec %s %s "$@"\n' "$(command -v php)" "/app/examples/echo/bin/echo.php" > "$dir/echo"
chmod +x "$dir/echo"
dotnet tool restore
dotnet tool run xihan plugin verify --dir "$dir" --config '{"greeting":"hello"}' --sample 'echoes.create={"text":"hi"}' --exclude echoes.crash --envelopes events.list "$@"
```

脚本同样放在临时目录，挂进容器（如 `-v "<临时目录>:/scratch"`）后 `sh /scratch/<脚本>` 运行。
