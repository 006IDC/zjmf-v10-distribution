# 安全问题反馈

请使用本仓库的 [GitHub 私密报告入口](https://github.com/006IDC/zjmf-v10-distribution/security/advisories/new) 提交安全问题。普通功能问题可以使用 Issues。

请注明插件版本、V10 版本、影响范围，以及用模拟数据复现问题的最少步骤和预期结果。请勿提供密码、密钥、真实客户资料或生产环境地址。修复发布前请勿公开可用于复现安全问题的细节。

## 提交与发布前检查

推送分支、提交 PR 和发布版本时，GitHub Actions 用 Gitleaks 检查当前提交可达的代码历史、提交说明及工作目录。验包时检查 ZIP 内容和文档，发布时在签名与上传前再检查最终附件。命中规则或扫描失败会中止相应检查。公开日志不输出命中值。

推送到公开分支后才运行的检查无法撤回已经公开的数据。请在本机使用 Gitleaks 8.30.1，提交前运行 `gitleaks git --pre-commit --staged --config .github/privacy.toml --redact=100 --ignore-gitleaks-allow`，完整克隆中可运行 `bash .github/privacy.sh source`，打包后运行 `bash .github/privacy.sh package`。请使用虚构测试数据和 example.invalid 邮箱。已公开的真实凭据应立即撤销或轮换。
