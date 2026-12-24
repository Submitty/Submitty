# -*- mode: ruby -*-
# vi: set ft=ruby :
#
# Global settings for the Vagrantfile: CI detection, VM resources, base boxes,
# and host platform detection.

require 'json'

# Root of the Submitty repository (where the Vagrantfile lives).
SUBMITTY_ROOT = File.expand_path('../../..', __dir__)

ON_CI = !ENV.fetch('CI', '').empty?

# VM resource configuration
if ARGV[0] == 'workers'
  # if this is a worker machine, do not allocate as much memory. (scaling concerns)
  VM_MEMORY = ENV.fetch('VM_MEMORY', ON_CI ? '1024' : '2048').to_i
  VM_CPUS = ENV.fetch('VM_CPUS', ON_CI ? '1' : '2').to_i
else
  VM_MEMORY = ENV.fetch('VM_MEMORY', ON_CI ? '1024' : '4096').to_i
  VM_CPUS = ENV.fetch('VM_CPUS', ON_CI ? '1' : '4').to_i
end

# Should all be base Ubuntu boxes that use the same version
BASE_BOXES = Hash.new('SubmittyBot/ubuntu22-dev')
BASE_BOXES[:base]          = 'bento/ubuntu-22.04'
BASE_BOXES[:arm_bento]     = 'bento/ubuntu-22.04-arm64'
BASE_BOXES[:libvirt]       = 'generic/ubuntu2204'
BASE_BOXES[:arm_mac_qemu]  = 'perk/ubuntu-2204-arm64'

HostInfo = Struct.new(:arm, :apple_silicon, :use_prebuilt_version, :custom_box, :base_box, keyword_init: true)

# Detects the host platform and box-related environment options. This reads ENV,
# so call it after `config.env.enable` so that values from a .env file are used.
def detect_host
  arch = `uname -m`.chomp
  arm = arch == 'arm64' || arch == 'aarch64'
  apple_silicon = Vagrant::Util::Platform.darwin? && (arm || (`sysctl -n machdep.cpu.brand_string`.chomp.start_with? 'Apple M'))

  HostInfo.new(
    arm: arm,
    apple_silicon: apple_silicon,
    use_prebuilt_version: !ENV.fetch('PREBUILT_VERSION', '').empty?,
    custom_box: ENV.has_key?('VAGRANT_BOX'),
    base_box: ENV.has_key?('BASE_BOX') || ENV.has_key?('FROM_SCRATCH') || apple_silicon || arm
  )
end
