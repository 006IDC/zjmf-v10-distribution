# 参与维护

请从 main 建立分支，说明改动解决的问题和验证结果。修复缺陷时请加入对应回归测试，测试只使用模拟数据。安全问题请按 [安全反馈说明](SECURITY.md) 私下提交。

## 本地验证

在干净的提交上运行以下命令。构建脚本读取 Git 中已提交的文件，工作区未提交的修改不会进入安装包。

```sh
find . -name '*.php' -print0 | xargs -0 -n1 php -l
php tests/run.php
python3 tools/build.py
(cd dist && sha256sum -c SHA256SUMS.txt)
```

## 发布

同步更新入口版本、`docs/RELEASE-ASSETS.json`、版本说明和安装文档。正式版还应同步更新 README 中的下载链接。提交前核对 ZIP 的目录、清单和校验值。禁止把宿主程序、真实运行数据或凭据放入仓库。

合并后使用与清单一致的版本标签。正式版使用 `vX.Y.Z`，候选版使用 `vX.Y.Z-rc.N` 并将 `prerelease` 设为 true。工作流先在草稿中上传附件，再公开锁定。发布后如需修订安装包，请递增版本。

发布新版时同步更新 `docs/RELEASE-ASSETS.json` 中的 `archive_time_utc`，使用晚于上版的 UTC 时间，秒数取偶数。构建后运行 `python3 tests/template_upgrade.py`。保留旧页编译缓存，在测试站通过智简魔方后台升级同标识应用，核对新版页面与业务操作。
