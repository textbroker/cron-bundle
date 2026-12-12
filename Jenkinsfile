#!groovy

def newParameters = []

newParameters = getDefaultParameters()

triggers = getGitHubBuildTriggers(
        'textbroker/cron-bundle', // full_repository_name
        false, //triggerNightlyOnDevelopPush
        false, //triggerTestingOnReleasePush
        false //triggerProductionOnMasterPush
    )

properties([
    disableConcurrentBuilds(),

    // only keep last 10 builds
    [$class: 'BuildDiscarderProperty', strategy: [$class: 'LogRotator', numToKeepStr: '10']],

    pipelineTriggers(triggers),
    parameters(newParameters)

])


pipeline {
    agent { label 'debian-php' }

    environment {
        TMP_DIRECTORY = pwd(tmp: true)
    }


    stages {

        stage('info') {
            steps {
                sh 'printenv'
            }
        }

        stage('prepare sources') {
          when { expression { !isGitHubMergeRequest() } }
           steps {
               checkoutGitHub()
           }
        }

        stage('prepare merge request sources') {
            when { expression { isGitHubMergeRequest() } }

            steps {
                prepareGitHubMergeRequest()
            }
        }

        stage('install dependencies') {
            steps {
                executeAnsibleTag('dev-dependencies')
            }
        }

        stage('lint') {
            steps {
                executeAnsibleTag('lint')
            }
        }


        stage('test') {
            steps {
                executeAnsibleTag('test')
                publishUnitTestResults('var/cache/phpunit')
                publishHTML([allowMissing: false, alwaysLinkToLastBuild: false, keepAll: false, reportDir: 'var/cache/phpunit', reportFiles: 'index.html', reportName: 'Code Coverage', reportTitles: ''])
            }
        }

        stage('build release') {
            steps {
                executeAnsibleTag('prod-dependencies')
                executeAnsibleTag('build')

                executeAnsibleTag('create-artifact')
                archive "dist.tgz"
            }
        }


        stage('deploy') {
            when { expression { params.DEPLOY == true }}
            steps {
                executeAnsibleTagRemote('deploy')
            }
        }
    }
}
